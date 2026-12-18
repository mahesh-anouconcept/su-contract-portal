<?php

namespace App\ContractEngine;

use App\Allowances\AllowanceLimits;
use App\Allowances\Allowances;
use App\Auth\ClientInvitations;
use App\ContractEngine\Blocks\AccessCeilingBlock;
use App\ContractEngine\Blocks\ApprovalBlock;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\InvoiceScheduleBlock;
use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\ContractEngine\Components\AllowanceDrift;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Guided\SetupChoices;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Enums\WhoOrders;
use App\Lunar\Models\ContractProduct;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Orders\OrderApprovals;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;

/**
 * "Check and publish": what is missing before a contract can go live, and the publish itself.
 *
 * Publishing re-runs every block's own checks, then freezes the parts as the contract's next version (ContractVersions::publish). The
 * first publish also moves the contract from Draft to Live, in the same transaction: the contract
 * row is locked and the change is audited. The client permission ceiling travels inside the
 * version and applies when the version starts (ClientAccess reads it from ContractVersions::live).
 * The first publish also needs a product and a main admin (blockers()). Later publishes add a version and leave the status alone. The first publish also releases the
 * invitations held since set-up began (ClientInvitations::releaseHeld): one email per person, after commit.
 *
 * @phpstan-import-type Blocks from ContractSettings
 */
final class ContractPublisher
{
    public function __construct(
        private readonly ContractContext $context,
        private readonly ContractVersions $versions,
        private readonly BlockRegistry $registry,
        private readonly ContractParts $contractParts,
    ) {}

    /**
     * What stops the contract going live, part by part, in reading order. Empty when it is ready.
     *
     * @return array<string, list<string>> part name => plain reasons
     */
    public function missing(): array
    {
        $stored = ContractPart::query()->get()->keyBy(fn (ContractPart $part): string => $part->part->value);
        $missing = [];

        foreach (ContractPartName::cases() as $part) {
            $reasons = $this->registry->missing($part, $stored->get($part->value)->blocks ?? []);

            if ($reasons !== []) {
                $missing[$part->value] = $reasons;
            }
        }

        $invoices = collect($stored->get(ContractPartName::Invoices->value)->blocks ?? [])->firstWhere('type', 'invoice_schedule');
        $client = collect($stored->get(ContractPartName::BasicInfo->value)->blocks ?? [])->firstWhere('type', 'client_details');

        if ($invoices !== null && InvoiceScheduleBlock::lacksContactEmail((array) $invoices['data'], (array) ($client['data'] ?? []))) {
            $missing[ContractPartName::Invoices->value][] = InvoiceScheduleBlock::NO_CONTACT_EMAIL;
        }

        return $missing;
    }

    public function hasProducts(): bool
    {
        return ContractProduct::query()->exists();
    }

    /** A main admin exists, invited or held (the invitation of a contract that is not live yet is held, not lost). */
    public function hasMainAdmin(): bool
    {
        return Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->exists();
    }

    /**
     * Task G2: what stops the FIRST publish besides the rule parts. A contract with no product or no main
     * admin would go live with nothing to order and nobody to sign in. Later publishes have neither check.
     *
     * @return list<string> plain reasons; empty when nothing blocks
     */
    public function blockers(): array
    {
        if (ContractVersion::query()->exists()) {
            return [];
        }

        return array_values(array_filter([
            $this->hasProducts() ? null : 'Add at least one product to the contract’s catalogue.',
            $this->hasMainAdmin() ? null : 'Choose the main admin: invite them or add them to a head office.',
        ]));
    }

    /**
     * @param  string  $effectiveOn  a Sydney date (Y-m-d), today or later
     * @param  string  $seen  ContractParts::stateToken() when the person's publish dialog opened
     *
     * @throws ContractRulesRefused
     */
    public function publish(string $effectiveOn, AllowanceMode $allowanceMode, Staff $by, string $seen): ContractVersion
    {
        $endedNow = false;
        $version = DB::transaction(function () use ($effectiveOn, $allowanceMode, $by, $seen, &$endedNow): ContractVersion {
            StaffActor::require($by, ContractVersions::PUBLISH_PERMISSION);
            $contract = Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();

            // An ended contract may be published: a version with a later end date brings it back (G2).
            if ($contract->status === ContractStatus::Archived) {
                throw new ContractRulesRefused('This contract is archived, so it can’t be published.');
            }

            if (! hash_equals($this->contractParts->stateToken(), $seen)) {
                throw new ContractRulesRefused('Someone changed this contract after you opened the dialog. Reload, check it again, then publish.');
            }

            if ($this->missing() !== []) {
                throw new ContractRulesRefused('The contract isn’t ready: finish every part first.');
            }

            if (($blockers = $this->blockers()) !== []) {
                throw new ContractRulesRefused('The contract can’t go live yet. '.implode(' ', $blockers));
            }

            $parts = ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks])->all();
            $parts = $this->recheck($parts);
            $version = $this->versions->publish($parts, $this->windows($parts), $effectiveOn, $allowanceMode, $by);
            // Moving between "never resets" and a periodic allowance re-windows the open accounts (a later-dated version does it the day it starts).
            app(Allowances::class)->alignPeriodsToTerms();
            // The client step is the main admin's alone: a step waiting on anyone else goes to Southern Uniforms now, not at the next hourly run.
            app(OrderApprovals::class)->rerouteAllWithoutApprover();

            if ($contract->status === ContractStatus::Draft) {
                $contract->forceFill(['status' => ContractStatus::Live]);
            }

            // A version that has started with a later end date brings an Ended contract back to Live, and a new one may start the Ending phase.
            $endedNow = $this->settle($contract);
            $contract->save();

            // Last step, in the same transaction: a refusal above (or a rollback) leaves every invitation held. Emails go out after commit.
            app(ClientInvitations::class)->releaseHeld();

            return $version;
        });

        // A publish that ended the contract at once cancels its open orders, exactly as "End now" does.
        if ($endedNow) {
            app(ContractLifecycle::class)->sweepOpenOrders();
        }

        return $version;
    }

    /**
     * Rolls back to an older version: the same checks as a publish run on the old snapshot, so a
     * version that went stale (a product that left the contract, or a payer or approval rule that no longer fits) is refused
     * with the same refusal. A success releases held invitations exactly as a publish does.
     * Needs both RollBack:Contract and Publish:Contract.
     *
     * @param  string  $effectiveOn  a Sydney date (Y-m-d), today or later
     *
     * @throws ContractRulesRefused
     */
    public function rollBack(ContractVersion $target, string $effectiveOn, Staff $by, ?string $reason = null): ContractVersion
    {
        $endedNow = false;
        $version = DB::transaction(function () use ($target, $effectiveOn, $by, $reason, &$endedNow): ContractVersion {
            StaffActor::require($by, ContractVersions::PUBLISH_PERMISSION);
            StaffActor::require($by, ContractVersions::ROLL_BACK_PERMISSION);
            $contract = Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();

            $source = ContractVersion::query()->whereKey($target->getKey())->first()
                ?? throw new ContractRulesRefused('That version isn’t one of this contract’s.');

            $this->recheckFrozen($source->snapshot['parts'] ?? []);
            $version = $this->versions->rollBackTo($source, $effectiveOn, $by, $reason);
            app(Allowances::class)->alignPeriodsToTerms();
            $endedNow = $this->settle($contract);
            $contract->save();
            app(ClientInvitations::class)->releaseHeld();

            return $version;
        });

        if ($endedNow) {
            app(ContractLifecycle::class)->sweepOpenOrders();
        }

        return $version;
    }

    /**
     * Moves the locked contract to the status its dates now give (a new version may bring it back, or end it).
     *
     * @return bool true if the contract became Ended in this step
     */
    private function settle(Contract $contract): bool
    {
        $was = $contract->status;
        app(ContractLifecycle::class)->apply($contract);

        return $contract->status === ContractStatus::Ended && $was !== ContractStatus::Ended;
    }

    /**
     * Runs every block's own rules and checks again on the stored data, so a version can never freeze a
     * block that went stale after it was saved (for example a decoration price for a product
     * that has since left the contract).
     *
     * @param  array<string, Blocks>  $parts
     * @return array<string, Blocks> the same parts, each block's data as its checks cleaned it (a stored "1" is the integer 1), so the version freezes
     *                               exactly what the engine will read, not what happened to be stored
     *
     * @throws ContractRulesRefused
     */
    private function recheck(array $parts): array
    {
        foreach ($parts as $name => $blocks) {
            foreach ($blocks as $index => $block) {
                $definition = $this->registry->find(ContractPartName::from($name), $block['type']);

                try {
                    $parts[$name][$index]['data'] = $definition->validate($block['data']);
                } catch (ValidationException $e) {
                    throw new ContractRulesRefused("The “{$definition->label()}” block has a setting that isn’t allowed: ".(collect($e->errors())->flatten()->first() ?? 'check it again.'));
                }
            }
        }

        $parts = self::withWhoOrdersFromPeopleAndPlaces($parts);
        $this->recheckAcrossBlocks($parts);
        $this->refuseDrift($parts);

        return $parts;
    }

    /**
     * "Who signs in and orders?" is asked only in People and places (plan 1b and 3, piece 2). At publish its answer is copied into the
     * version's Who can order block (who_orders, which OrderRules reads), and the version's ceiling allows ordering for other people
     * exactly when admins order for others (others or both). Main admin never ticks it.
     *
     * A contract whose People and places has no answer yet keeps the value in its Who can order block (tests and contracts saved before
     * the question moved); with no value in either, the publish is refused. Only a publish sets these, so a version already published
     * keeps what it was frozen with.
     *
     * @param  array<string, Blocks>  $parts
     * @return array<string, Blocks>
     *
     * @throws ContractRulesRefused
     */
    public static function withWhoOrdersFromPeopleAndPlaces(array $parts): array
    {
        $valid = fn (mixed $value): ?string => is_string($value) && WhoOrders::tryFrom($value) !== null ? $value : null;
        $asked = null;
        $stored = null;
        $hasWhoCanOrder = false;

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === StructureLimitsBlock::TYPE) {
                    $asked ??= $valid($block['data'][StructureLimitsBlock::WHO_ORDERS] ?? null);
                }

                if ($block['type'] === 'who_can_order') {
                    $hasWhoCanOrder = true;
                    $stored ??= $valid($block['data']['who_orders'] ?? null);
                }
            }
        }

        $whoOrders = $asked ?? $stored;

        if ($hasWhoCanOrder && $whoOrders === null) {
            throw new ContractRulesRefused('In People and places, choose who signs in and orders.');
        }

        foreach ($parts as $name => $blocks) {
            foreach ($blocks as $index => $block) {
                if ($block['type'] === 'who_can_order') {
                    $parts[$name][$index]['data']['who_orders'] = $whoOrders;
                }

                if ($block['type'] === 'access_ceiling') {
                    $parts[$name][$index]['data']['permissions'] = AccessCeilingBlock::withOrderingFrom(array_values(array_filter((array) ($block['data']['permissions'] ?? []), 'is_string')), $whoOrders);
                }
            }
        }

        return $parts;
    }

    /**
     * The checks a publish runs that depend on today's contract, run on an old frozen snapshot: each
     * block's own cross-checks (a product that has left the contract is refused), then the rules
     * across blocks. The block rules are not run again: a snapshot is already tidied and was valid when it was frozen.
     *
     * @param  array<string, Blocks>  $parts
     *
     * @throws ContractRulesRefused
     */
    private function recheckFrozen(array $parts): void
    {
        foreach ($parts as $name => $blocks) {
            foreach ($blocks as $block) {
                $this->registry->find(ContractPartName::from($name), $block['type'])->check($block['data']);
            }
        }

        $this->recheckAcrossBlocks($parts, frozen: true);
    }

    /**
     * @param  array<string, Blocks>  $parts
     *
     * @throws ContractRulesRefused
     */
    private function recheckAcrossBlocks(array $parts, bool $frozen = false): void
    {
        BlueprintConnections::check($parts, [], $frozen);
        $data = $this->dataByType($parts);
        $this->refuseChargesTheShopCannotMakeYet($data);

        if (($data['who_pays']['payer_model'] ?? null) === 'person' && ($data['approval']['mode'] ?? null) === 'over_allocation_only') {
            throw new ContractRulesRefused('When each person pays for everything, “'.SetupChoices::APPROVAL_OVER.'” has no meaning. In Approval, '.SetupChoices::chooseOne(collect(ApprovalBlock::MODES)->except('over_allocation_only')->all()).'.');
        }

        // A new version holds only current choices (SetupChoices), the same ones the go-live checklist names. A frozen version being
        // rolled back is not re-judged here: it was valid when it was published.
        if (! $frozen) {
            foreach (SetupChoices::problems($data, AllowanceLimits::isSet()) as $problem) {
                throw new ContractRulesRefused(ComponentCatalogue::all()[$problem['component']]['label'].': '.$problem['text'].'.');
            }
        }
    }

    /**
     * The Allowance card and the real allowance rules must agree (AllowanceDrift). Runs at publish, not on rollback: the rules are live data,
     * not part of a snapshot.
     *
     * @param  array<string, Blocks>  $parts
     *
     * @throws ContractRulesRefused
     */
    private function refuseDrift(array $parts): void
    {
        $problems = AllowanceDrift::problems($parts);

        if ($problems !== []) {
            throw new ContractRulesRefused($problems[0]);
        }
    }

    /**
     * What the Allowance card says that the real allowance rules do not match, in plain words. The "Before it can go live" panel shows it.
     *
     * @return list<string>
     */
    public function drift(): array
    {
        return AllowanceDrift::problems(ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks])->all());
    }

    /**
     * Checkout writes product lines only, so a freight charge or a decoration price would be agreed with the
     * client but never billed. Until the engine charges them (B4c), a version that carries one is refused.
     * A free or "included in the item price" freight, and decoration with no price, publish as usual.
     *
     * @param  array<string, array<string, mixed>>  $data  the first block of each type
     *
     * @throws ContractRulesRefused
     */
    private function refuseChargesTheShopCannotMakeYet(array $data): void
    {
        if (in_array($data['freight']['mode'] ?? null, ['employer', 'employee'], true)) {
            throw new ContractRulesRefused('Freight that someone pays can’t be published yet, because checkout doesn’t charge it. In Delivery, choose “Free freight” or “Included in the item price”.');
        }

        foreach ($data['decoration']['applies'] ?? [] as $row) {
            if (($row['price_cents'] ?? 0) > 0) {
                throw new ContractRulesRefused('A decoration price can’t be published yet, because checkout doesn’t charge it. In Embroidery and decoration, set each price to 0.00 (included in the item price).');
            }
        }
    }

    /**
     * The time windows the blocks set; the rest take 12C's defaults.
     *
     * @param  array<string, Blocks>  $parts
     * @return array<string, int>
     */
    private function windows(array $parts): array
    {
        $data = $this->dataByType($parts);

        return array_filter([
            'order_edit_hours' => $data['who_can_order']['order_edit_hours'] ?? null,
            'return_days' => $data['returns']['return_days'] ?? null,
            'approval_expiry_days' => $data['approval']['expiry_days'] ?? null,
            'cover_days' => $data['allowance']['cover_days'] ?? null,
        ], fn (?int $days): bool => $days !== null);
    }

    /**
     * @param  array<string, Blocks>  $parts
     * @return array<string, array<string, mixed>>
     */
    private function dataByType(array $parts): array
    {
        $data = [];

        foreach ($parts as $blocks) {
            foreach ($blocks as $block) {
                $data[$block['type']] ??= $block['data'];
            }
        }

        return $data;
    }
}
