<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\ContractEngine\Components\FieldSettings;
use App\ContractEngine\Guided\SetupChoices;
use App\Enums\DeliveryDestination;
use App\Lunar\Models\Product;
use App\Lunar\Staff\Cents;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Models\OrderApproval;
use App\Support\ContractContext;

/**
 * "Preview as" on a draft contract: what a person in a role would see, read from the draft's own settings, catalogue, allowance rules and
 * accounts in the contract in context. Read-only: nothing is written and nothing is invented. A person who may not see the catalogue or the
 * people gets a plain line saying so instead of the values.
 */
final class ContractPreview
{
    public const STAFF = 'staff';

    public const MANAGER = 'manager';

    /** The roles a person can preview, by the words the screen uses. */
    public const ROLES = [self::STAFF => 'Staff member', self::MANAGER => 'Branch manager'];

    /** How many product names a line lists before it says "and n more". */
    private const PRODUCTS_SHOWN = 8;

    public function __construct(private readonly ContractContext $context, private readonly ContractCatalogueWrites $catalogue) {}

    /**
     * @param  bool  $seeCatalogue  may the person see the contract's products and prices
     * @param  bool  $seePeople  may the person see people's names
     * @return array{title: string, lines: list<string>}
     */
    public function as(string $role, bool $seeCatalogue, bool $seePeople): array
    {
        abort_unless($this->context->has() && isset(self::ROLES[$role]), 404);
        $data = $this->settings();

        return [
            'title' => 'Shop, as a '.mb_strtolower(self::ROLES[$role]),
            'lines' => $role === self::STAFF ? $this->staff($data, $seeCatalogue) : $this->manager($data, $seePeople),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $data
     * @return list<string>
     */
    private function staff(array $data, bool $seeCatalogue): array
    {
        if ($this->whoOrders($data) === 'others') {
            return ['Staff have no sign-in in this contract. Their manager orders for them.'];
        }

        return [
            $this->allowance($data),
            $this->products($seeCatalogue),
            $this->delivery($data),
            $this->orderFields(),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $data
     * @return list<string>
     */
    private function manager(array $data, bool $seePeople): array
    {
        $site = $this->firstSite();
        $people = $site === null ? 0 : Membership::query()->where('account_id', $site->getKey())->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')->count();
        $waiting = OrderApproval::query()->where('decision', OrderApproval::PENDING)->count();
        $approval = SetupChoices::approvalLine(is_string($data['approval']['mode'] ?? null) ? $data['approval']['mode'] : null, is_string($data['approval']['over_allocation_approver'] ?? null) ? $data['approval']['over_allocation_approver'] : null);
        $schedule = isset($data['invoice_schedule']['billing_cycle_days']) ? ContractFlowSummary::scheduleLabel((int) $data['invoice_schedule']['billing_cycle_days']) : null;

        return [
            'Ordering for: '.($site === null ? 'no site yet' : $people.($people === 1 ? ' person' : ' people').' at '.$site->name.($seePeople ? '' : ' (names are hidden from you)')),
            'Approvals waiting: '.$waiting.($approval === null ? '' : '. '.$approval),
            'Invoices: '.($schedule === null ? 'the billing cycle is not chosen yet' : mb_strtolower($schedule)).', itemised by site',
        ];
    }

    /** @param  array<string, array<string, mixed>>  $data */
    private function allowance(array $data): string
    {
        $groups = AllowanceGroup::query()->orderBy('id')->get();
        $period = $data['allowance']['period_months'] ?? null;
        $when = match (true) {
            $period === null => '',
            (int) $period === 0 => ' for the whole contract',
            (int) $period === 12 => ' this year',
            default => ' every '.(int) $period.' months',
        };

        $parts = [];

        foreach ($groups as $group) {
            $rule = AllowanceRule::query()->where('allowance_group_id', $group->getKey())->get()->sortBy(fn (AllowanceRule $rule): int => $rule->specificity())->first();

            if ($rule instanceof AllowanceRule) {
                $parts[] = $group->isMoney() ? $group->show($rule->amount()).' left' : $rule->amount().' '.mb_strtolower($group->name).' left';
            }
        }

        return $parts === [] ? 'No allowance: nothing limits an order' : 'Your allowance: '.implode(' and ', $parts).$when;
    }

    private function products(bool $seeCatalogue): string
    {
        if (! $seeCatalogue) {
            return 'Products and prices: you may not see the catalogue';
        }

        $overview = $this->catalogue->overview($this->context->contract());

        if ($overview['products'] === []) {
            return 'No products in this contract yet';
        }

        $names = Product::query()->whereKey($overview['products'])->orderBy('id')->get();
        $prices = [];

        foreach ($overview['variants'] as $variantId => $productId) {
            isset($overview['prices'][$variantId]) && $prices[$productId][] = $overview['prices'][$variantId];
        }

        $lines = $names->map(fn (Product $product): string => (string) ($product->translateAttribute('name') ?: 'Product '.$product->getKey()).' '.(isset($prices[$product->getKey()]) ? Cents::format((int) min($prices[$product->getKey()])) : 'no price yet'))->all();
        $more = count($lines) - self::PRODUCTS_SHOWN;

        return implode(' · ', array_slice($lines, 0, self::PRODUCTS_SHOWN)).($more > 0 ? ' · and '.$more.' more' : '');
    }

    /** @param  array<string, array<string, mixed>>  $data */
    private function delivery(array $data): string
    {
        $destinations = (array) ($data['delivery']['destinations'] ?? []);
        $first = (string) ($data['delivery']['default_destination'] ?? ($destinations[0] ?? ''));

        if ($first === '') {
            return 'Delivery is not set yet';
        }

        $site = Account::query()->whereNotNull('parent_id')->orderBy('id')->first();

        return 'Deliver to: '.match ($first) {
            DeliveryDestination::Branch->value => $site === null ? 'their site' : $site->name.' (your site)',
            DeliveryDestination::Person->value => 'your home address',
            default => mb_strtolower(DeliveryDestination::options()[$first] ?? $first),
        };
    }

    private function orderFields(): string
    {
        $labels = [];

        foreach (ContractPart::query()->get() as $part) {
            foreach ($part->blocks as $block) {
                foreach ($block['type'] === BlueprintBlock::TYPE ? ($block['data']['fields'] ?? []) : [] as $field) {
                    ($field['engine'] ?? null) === null && FieldSettings::askedAtCheckout($field) && in_array('order_form', (array) ($field['shows_on'] ?? []), true) && $labels[] = (string) $field['label'];
                }
            }
        }

        return $labels === [] ? 'Nothing extra is asked when you order' : implode(', ', $labels).(count($labels) === 1 ? ' is' : ' are').' asked when you order';
    }

    /** The first branch or site under the head office (or the head office itself when it has none): where the preview person works. */
    private function firstSite(): ?Account
    {
        return Account::query()->whereNotNull('parent_id')->orderBy('id')->first() ?? Account::query()->orderBy('id')->first();
    }

    /** @param  array<string, array<string, mixed>>  $data */
    private function whoOrders(array $data): ?string
    {
        $who = $data[StructureLimitsBlock::TYPE][StructureLimitsBlock::WHO_ORDERS] ?? $data['who_can_order']['who_orders'] ?? null;

        return is_string($who) ? $who : null;
    }

    /**
     * The draft's engine settings by block type.
     *
     * @return array<string, array<string, mixed>>
     */
    private function settings(): array
    {
        $data = [];

        foreach (ContractPart::query()->get() as $part) {
            foreach ($part->blocks as $block) {
                $block['type'] !== BlueprintBlock::TYPE && $data[$block['type']] = (array) $block['data'];
            }
        }

        return $data;
    }
}
