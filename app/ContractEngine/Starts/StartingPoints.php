<?php

namespace App\ContractEngine\Starts;

use App\Allowances\AllowanceRules;
use App\Auth\ClientInvitations;
use App\Auth\StaffContracts;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\Guided\GuidedContract;
use App\ContractEngine\Guided\GuidedTree;
use App\ContractEngine\NewContract;
use App\ContractEngine\StaffActor;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Lunar\Catalogue;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use App\Models\Contract;
use App\Models\ContractCanvasLayout;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * A starting point is a copy of one contract's setup (plan 1a and 5): every part's blocks, the Structure layout and its field groups, the
 * products with their contract prices, and the allowance groups and rules. It never holds a client: no people, accounts, invitations,
 * orders, invoices or addresses, no history, and the client's name, contact, help contact and the last day of ordering are cleared.
 *
 * capture() reads a contract's setup into plain data (a draft contract gives its draft; any other contract gives its newest published version,
 * the one in force). build() makes a new draft from that data with the same audited saves as New contract (NewContract, ContractParts,
 * ContractCatalogueWrites, AllowanceRules), in one transaction: a refusal leaves no contract behind. Copy another contract and Start from a
 * template both end here, so there is one way to start from a copy.
 *
 * @phpstan-type Setup array{parts: array<string, list<array<string, mixed>>>, layout: array<string, array{x: int, y: int}>, products: list<array{variant_id: int, price_cents: int|null}>, allowances: list<array{name: string, unit: string, product_ids: list<int>, rules: list<array<string, mixed>>}>}
 */
final class StartingPoints
{
    /** The needs of a copy, beyond the permission to create a contract. */
    public const PRODUCT_PERMISSIONS = ['Update:ContractProduct', 'Update:ContractPrice', 'ViewAny:ContractCatalogue'];

    public function __construct(private readonly ContractContext $context, private readonly ContractParts $parts, private readonly NewContract $new, private readonly ContractCatalogueWrites $catalogue, private readonly AllowanceRules $allowances, private readonly Catalogue $prices, private readonly GuidedContract $guided) {}

    /**
     * What a contract's setup holds, as plain data. The caller names the permission the person needs; this also requires that the person may
     * see the contract (StaffActor, inside its context). Nothing is written.
     *
     * @return Setup
     *
     * @throws ContractRulesRefused when the person may not see the contract
     */
    public function capture(Contract $source, Staff $by, string $permission): array
    {
        $visible = StaffContracts::query($by)->whereKey($source->getKey())->first() ?? throw new ContractRulesRefused('Choose a contract from the list.');

        return $this->context->run($visible, function () use ($by, $permission, $visible): array {
            StaffActor::require($by, 'ViewAny:Contract');
            StaffActor::require($by, $permission);

            $parts = self::withoutClient($this->sourceParts($visible));
            $keys = [];

            foreach ($parts as $blocks) {
                foreach ($blocks as $block) {
                    $block['type'] === BlueprintBlock::TYPE && $keys[] = $block['key'];
                }
            }

            $prices = $this->prices->unitPricesByVariant();

            return [
                'parts' => $parts,
                'layout' => array_intersect_key((array) (ContractCanvasLayout::query()->first()->cards ?? []), array_flip($keys)),
                'products' => ContractProductVariant::query()->orderBy('product_variant_id')->pluck('product_variant_id')->map(fn (mixed $id): array => ['variant_id' => (int) $id, 'price_cents' => $prices[(int) $id] ?? null])->all(),
                'allowances' => AllowanceGroup::query()->with(['products', 'rules'])->orderBy('id')->get()->map(fn (AllowanceGroup $group): array => [
                    'name' => $group->name,
                    'unit' => $group->unit,
                    'product_ids' => $group->products->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->all(),
                    // A rule for one site names an account of this client: the new contract has none, so it is not copied.
                    'rules' => $group->rules->filter(fn (AllowanceRule $rule): bool => $rule->account_id === null)->map(fn (AllowanceRule $rule): array => array_filter([
                        'kind' => $rule->kind, 'quantity' => $rule->quantity, 'amount_cents' => $rule->amount_cents,
                        'department' => $rule->department, 'employment_type' => $rule->employment_type, 'job_role' => $rule->job_role,
                    ], fn (mixed $value): bool => $value !== null))->values()->all(),
                ])->all(),
            ];
        });
    }

    /**
     * Copy another contract: a new draft named $name with the setup of contract $sourceId. The source must be one the person may see; an id
     * they may not see is refused here, whatever the screen offered.
     *
     * @param  array{name: string, email: string}|null  $contact  the main contact (GuidedTree::contact()), set in the same transaction
     *
     * @throws ContractRulesRefused
     */
    public function copy(int $sourceId, string $name, Staff $by, ?array $contact = null): Contract
    {
        $source = StaffContracts::query($by)->whereKey($sourceId)->first() ?? throw new ContractRulesRefused('Choose a contract from the list.');

        return $this->build($this->capture($source, $by, 'Create:Contract'), $name, $by, $contact);
    }

    /**
     * Makes a new draft contract named $name from a captured setup, in one transaction.
     *
     * @param  Setup  $setup
     * @param  array{name: string, email: string}|null  $contact  the main contact (GuidedTree::contact()): the client contact, the help contact and the main admin, as the guided questions set them
     *
     * @throws ContractRulesRefused
     */
    public function build(array $setup, string $name, Staff $by, ?array $contact = null): Contract
    {
        $actor = StaffActor::require($by, 'Create:Contract');
        StaffActor::require($actor, ContractParts::UPDATE_PERMISSION);
        $name = NewContract::cleanName($name);

        if ($name === '' || mb_strlen($name) > GuidedTree::MAX_NAME) {
            throw new ContractRulesRefused('Enter a client name of up to '.GuidedTree::MAX_NAME.' characters.');
        }

        $contact === null || StaffActor::require($actor, ClientInvitations::STAFF_PERMISSION);

        if ($setup['products'] !== []) {
            foreach (self::PRODUCT_PERMISSIONS as $permission) {
                StaffActor::require($actor, $permission);
            }
        }

        return DB::transaction(function () use ($setup, $name, $actor, $contact): Contract {
            $contract = $this->new->create($name, $actor);

            $this->context->run($contract, function () use ($setup, $name, $actor, $contract, $contact): void {
                $this->parts->startFrom(self::named($setup['parts'], $name), $setup['layout'], $actor);
                $this->addProducts($contract, $setup['products']);
                $this->addAllowances($setup['allowances'], $actor);
                $contact === null || $this->guided->setMainContact($contract, $contact, $actor);
            });

            return $contract;
        });
    }

    /**
     * The parts to copy: a draft gives its draft, any other contract its newest published version. A part the version does not hold falls
     * back to the draft.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function sourceParts(Contract $source): array
    {
        $parts = array_map(fn (ContractPart $part): array => $part->blocks, $this->parts->all());

        if ($source->status !== ContractStatus::Draft) {
            $version = app(ContractVersions::class)->live() ?? ContractVersion::query()->orderByDesc('number')->first();

            foreach ($version?->snapshot['parts'] ?? [] as $name => $blocks) {
                // A version keeps the places in order, the first being the default; the draft block holds the default by itself.
                $parts[$name] = array_map(function (array $block): array {
                    $block['type'] === 'delivery' && ! isset($block['data']['default_destination']) && $block['data']['default_destination'] = $block['data']['destinations'][0] ?? null;

                    return $block;
                }, $blocks);
            }
        }

        return array_intersect_key($parts, array_flip(array_map(fn (ContractPartName $name): string => $name->value, ContractPartName::cases())));
    }

    /**
     * Takes the client out of the parts, so a captured setup (and so a template) holds none: the client details are emptied, the help contact is
     * left out (the main contact question sets it) and the last day of ordering is cleared. The people, the main admin's invitation and the invoice recipient are not in the parts.
     *
     * @param  array<string, list<array<string, mixed>>>  $parts
     * @return array<string, list<array<string, mixed>>>
     */
    private static function withoutClient(array $parts): array
    {
        foreach ($parts as $part => $blocks) {
            $blocks = array_values(array_filter($blocks, fn (array $block): bool => $block['type'] !== 'help_contact'));

            foreach ($blocks as $at => $block) {
                $blocks[$at]['data'] = match ($block['type']) {
                    'client_details' => [],
                    'contract_dates' => ['ends_on' => null],
                    default => $block['data'],
                };
            }

            $parts[$part] = $blocks;
        }

        return $parts;
    }

    /**
     * The new client's name goes into the client details.
     *
     * @param  array<string, list<array<string, mixed>>>  $parts
     * @return array<string, list<array<string, mixed>>>
     */
    private static function named(array $parts, string $name): array
    {
        $basic = ContractPartName::BasicInfo->value;
        $found = false;

        foreach ($parts[$basic] ?? [] as $at => $block) {
            if ($block['type'] === 'client_details') {
                $parts[$basic][$at]['data'] = ['client_name' => $name];
                $found = true;
            }
        }

        // A source that never had client details (a blank contract) still gets the new client's name.
        $found || $parts[$basic] = [...($parts[$basic] ?? []), ['type' => 'client_details', 'key' => null, 'data' => ['client_name' => $name]]];

        return $parts;
    }

    /**
     * Every variant of the products the setup sold that is still in the catalogue goes on the contract, with its contract price, through the
     * staff grid save (one audited save, checked against what is stored).
     *
     * @param  list<array{variant_id: int, price_cents: int|null}>  $products
     */
    private function addProducts(Contract $contract, array $products): void
    {
        $present = ProductVariant::query()->whereHas('product')->whereIn('id', array_column($products, 'variant_id'))->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $rows = [];

        foreach ($products as $product) {
            in_array($product['variant_id'], $present, true) && $rows[$product['variant_id']] = ['wasSold' => false, 'before' => null, 'sell' => true, 'price' => $product['price_cents']];
        }

        $rows === [] || $this->catalogue->saveGrid($contract, $rows, 'Copied from another contract');
    }

    /**
     * @param  list<array{name: string, unit: string, product_ids: list<int>, rules: list<array<string, mixed>>}>  $groups
     */
    private function addAllowances(array $groups, Staff $by): void
    {
        $sold = ContractProductVariant::query()->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->unique()->all();

        foreach ($groups as $group) {
            $saved = $this->allowances->saveGroup(null, $group['name'], array_values(array_intersect($group['product_ids'], $sold)), $by, $group['unit']);
            $this->allowances->saveRules($saved, $group['rules'], $by);
        }
    }
}
