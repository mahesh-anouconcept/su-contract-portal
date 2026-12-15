<?php

namespace App\ContractEngine;

use App\Auth\StaffContracts;
use App\Enums\ContractPartName;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Price;
use App\Models\AllowanceGroup;
use App\Models\AllowanceGroupProduct;
use App\Models\AllowanceRule;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Currency;
use Lunar\Models\ProductVariant;
use OwenIt\Auditing\Events\AuditCustom;

/**
 * "Copy from a contract" on the New contract page: a new draft that starts from another contract's set-up. It copies the
 * rules (the draft parts), the products, the prices, the allowance groups and rules, and the role templates. It never
 * copies people, accounts, addresses or orders, nor the client's own details (legal name, ABN, contact, dates) or the
 * invoice recipient. The source must be one the staff member may see (their grants); nothing else can be named. The copy
 * is one transaction and is recorded in the activity log.
 */
final class ContractCopier
{
    /** Blocks that belong to the client, not to the set-up: the new contract keeps its own. */
    private const CLIENT_BLOCKS = ['client_details', 'contract_dates'];

    public function __construct(private readonly ContractDefaults $defaults, private readonly ContractContext $context) {}

    /**
     * @throws ContractRulesRefused when the source is not one the staff member may see, or the label is taken
     */
    public function copy(int $sourceId, string $label, string $legalName, Staff $by): Contract
    {
        $source = StaffContracts::query()->whereKey($sourceId)->first()
            ?? throw new ContractRulesRefused('You can’t copy from that contract. You don’t have access to it.');

        $set = $this->context->run($source, fn (): array => $this->read());

        return DB::transaction(function () use ($set, $source, $label, $legalName, $by): Contract {
            $contract = $this->defaults->create($label, $legalName, $by);

            $this->context->run($contract, function () use ($set, $contract, $source): void {
                $this->write($set);

                $contract->auditEvent = 'copied_from';
                $contract->isCustomEvent = true;
                $contract->auditCustomOld = [];
                $contract->auditCustomNew = ['copied_from_contract' => $source->getKey(), 'copied' => ['rules', 'products', 'prices', 'allowance groups and rules', 'role templates']];
                Event::dispatch(new AuditCustom($contract));
            });

            return $contract;
        });
    }

    /**
     * What the source holds, read inside the source contract.
     *
     * @return array<string, mixed>
     */
    private function read(): array
    {
        $variants = ContractProductVariant::query()->get(['product_id', 'product_variant_id']);
        $prices = Price::query()->where('priceable_type', ProductVariant::morphName())->get()->mapWithKeys(fn (Price $price): array => [(int) $price->priceable_id => (int) $price->getRawOriginal('price')]);

        return [
            'parts' => ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks])->all(),
            'products' => ContractProduct::query()->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->all(),
            'variants' => $variants->map(fn (ContractProductVariant $row): array => ['product_id' => (int) $row->product_id, 'variant_id' => (int) $row->product_variant_id])->all(),
            'prices' => $prices->all(),
            'groups' => AllowanceGroup::query()->with(['products', 'rules'])->get()->map(fn (AllowanceGroup $group): array => [
                'name' => $group->name,
                'products' => $group->products->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->all(),
                'rules' => $group->rules->filter(fn (AllowanceRule $rule): bool => $rule->account_id === null)->map(fn (AllowanceRule $rule): array => [
                    'kind' => $rule->kind, 'quantity' => (int) $rule->quantity, 'department' => $rule->department, 'employment_type' => $rule->employment_type, 'job_role' => $rule->job_role,
                ])->values()->all(),
            ])->all(),
            'roles' => ClientRole::query()->where('level', '<', ClientRole::MAIN_ADMIN_LEVEL)->get()->map(fn (ClientRole $role): array => ['name' => $role->name, 'level' => (int) $role->level, 'permissions' => $role->permissions])->all(),
        ];
    }

    /**
     * Writes the set into the contract in context.
     *
     * @param  array<string, mixed>  $set
     */
    private function write(array $set): void
    {
        $this->writeParts($set['parts']);

        foreach ($set['products'] as $productId) {
            $row = new ContractProduct;
            $row->product_id = $productId;
            $row->save();
        }

        foreach ($set['variants'] as $variant) {
            $row = new ContractProductVariant;
            $row->forceFill(['product_id' => $variant['product_id'], 'product_variant_id' => $variant['variant_id']])->save();
        }

        $this->writePrices($set['prices']);

        foreach ($set['groups'] as $group) {
            $this->writeGroup($group);
        }

        foreach ($set['roles'] as $role) {
            if (! ClientRole::query()->where('name', $role['name'])->exists()) {
                (new ClientRole)->fill($role)->save();
            }
        }
    }

    /** @param array<string, list<array{type: string, key: string, data: array<string, mixed>}>> $parts */
    private function writeParts(array $parts): void
    {
        foreach ($parts as $name => $blocks) {
            $kept = [];

            foreach ($blocks as $block) {
                if (in_array($block['type'], self::CLIENT_BLOCKS, true)) {
                    continue;
                }

                if ($block['type'] === 'invoice_schedule') {
                    $block['data'] = array_diff_key($block['data'], array_flip(['recipient_name', 'recipient_email']));
                }

                $kept[] = ['type' => $block['type'], 'data' => $block['data']];
            }

            $part = ContractPart::query()->where('part', ContractPartName::from($name)->value)->first() ?? new ContractPart;
            $own = $part->exists ? array_values(array_filter($part->blocks, fn (array $block): bool => in_array($block['type'], self::CLIENT_BLOCKS, true))) : [];
            $own = array_map(fn (array $block): array => ['type' => $block['type'], 'data' => $block['data']], $own);

            $part->forceFill(['part' => ContractPartName::from($name), 'blocks' => [...$own, ...$kept]])->save();
        }
    }

    /** @param array<int, int> $prices cents by variant id */
    private function writePrices(array $prices): void
    {
        if ($prices === []) {
            return;
        }

        $currencyId = Currency::query()->where('code', 'AUD')->where('decimal_places', 2)->value('id');
        $groupId = CustomerGroup::query()->sole()->getKey();

        foreach ($prices as $variantId => $cents) {
            $price = new Price;
            $price->forceFill(['priceable_type' => ProductVariant::morphName(), 'priceable_id' => $variantId, 'customer_group_id' => $groupId, 'currency_id' => $currencyId, 'price' => $cents])->save();
        }
    }

    /** @param array{name: string, products: list<int>, rules: list<array<string, mixed>>} $group */
    private function writeGroup(array $group): void
    {
        $row = new AllowanceGroup;
        $row->forceFill(['name' => $group['name']])->save();

        foreach ($group['products'] as $productId) {
            $link = new AllowanceGroupProduct;
            $link->forceFill(['allowance_group_id' => $row->getKey(), 'product_id' => $productId])->save();
        }

        foreach ($group['rules'] as $rule) {
            $new = new AllowanceRule;
            $new->forceFill(['allowance_group_id' => $row->getKey(), 'account_id' => null, ...$rule])->save();
        }
    }
}
