<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\WhoCanOrderBlock;
use App\ContractEngine\Blocks\WhoPaysBlock;
use App\Enums\ContractGroup;
use App\Enums\DeliveryDestination;
use App\Lunar\Models\ContractProduct;
use App\Models\AllowanceRule;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\UserInvitation;
use App\Support\ContractContext;

/**
 * What "Review and publish" shows, read from the saved draft only (it never writes): the checklist by group, the contract in
 * plain words, the spend-safety warning, the next version number, a scheduled version that a publish would replace, and
 * the invitations a first publish releases. Call it with the contract's context set.
 *
 * @phpstan-import-type State from ContractGroups
 */
final class ContractReview
{
    public function __construct(private readonly ContractGroups $groups, private readonly ContractContext $context) {}

    /**
     * One row per group: its state (done, needs_work, not_started), a plain line and the exact things still missing.
     *
     * @return list<array{group: string, label: string, state: string, line: string, reasons: list<string>}>
     */
    public function checklist(): array
    {
        $rows = [];

        foreach ($this->groups->all() as $value => $state) {
            $rows[] = [
                'group' => $value,
                'label' => ContractGroup::from($value)->label(),
                'state' => $state['state'],
                'line' => $state['items'] === [] ? $this->plainLine($value, $state['summary']) : $state['summary'],
                'reasons' => array_values(array_unique(array_column($state['items'], 'reason'))),
            ];
        }

        return $rows;
    }

    /** What a finished group holds, in a few plain words, for the checklist. */
    private function plainLine(string $group, string $fallback): string
    {
        $data = $this->blockData();
        $count = fn (string $type, string $key): int => count((array) ($data[$type][$key] ?? []));

        $line = match ($group) {
            'client' => implode(' · ', array_filter([$data['client_details']['client_name'] ?? null, isset($data['client_details']['abn']) ? 'ABN set' : null, isset($data['client_details']['contact_name']) ? 'contact '.$data['client_details']['contact_name'] : null])),
            'catalogue' => ($products = ContractProduct::query()->where('contract_id', $this->context->id())->count()).' '.($products === 1 ? 'product' : 'products'),
            'ordering' => implode(' · ', array_filter([isset($data['who_can_order']['who_orders']) ? (WhoCanOrderBlock::OPTIONS[$data['who_can_order']['who_orders']] ?? null) : null, isset($data['approval']['mode']) ? ($data['approval']['mode'] === 'none' ? 'no approvals' : 'approvals on') : null])),
            'payment' => isset($data['who_pays']['payer_model']) ? (WhoPaysBlock::MODELS[$data['who_pays']['payer_model']] ?? '') : '',
            'delivery' => $count('delivery', 'destinations') === 0 ? '' : implode(', ', array_map(fn (string $d): string => DeliveryDestination::options()[$d] ?? $d, (array) $data['delivery']['destinations'])),
            'returns' => isset($data['returns']['return_days']) ? (int) $data['returns']['return_days'].' days · '.$count('returns', 'reasons').' reasons' : '',
            'invoicing' => isset($data['invoice_schedule']['billing_cycle_days']) ? 'Every '.(int) $data['invoice_schedule']['billing_cycle_days'].' days' : '',
            default => '',
        };

        return $line === '' ? $fallback : $line;
    }

    /** @return list<string> */
    public function words(?string $clientName): array
    {
        return ContractFlowSummary::lines($this->parts(), $clientName);
    }

    /**
     * True when the employer pays, no approval applies and no allowance exists: an order then goes through with no limit.
     * An allowance is any allowance rule of the contract (live data), so a draft that has none gives the warning.
     */
    public function spendUnlimited(): bool
    {
        $data = $this->blockData();

        return ($data['who_pays']['payer_model'] ?? null) === 'employer'
            && ($data['approval']['mode'] ?? null) === 'none'
            && ! AllowanceRule::query()->exists();
    }

    /** The number the next publish gets. */
    public function nextNumber(): int
    {
        return (int) ContractVersion::query()->max('number') + 1;
    }

    /** The version waiting to start, if any: a publish now would replace it. */
    public function scheduled(): ?ContractVersion
    {
        return ContractVersion::query()->where('effective_from', '>', now())->orderBy('number')->first();
    }

    /** How many held invitations the first publish sends. */
    public function invitesToSend(): int
    {
        return UserInvitation::query()->held()->count();
    }

    /** @return array<string, list<array{type: string, key: string, data: array<string, mixed>}>> */
    private function parts(): array
    {
        return ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks])->all();
    }

    /** @return array<string, array<string, mixed>> block data by block type */
    private function blockData(): array
    {
        $data = [];

        foreach ($this->parts() as $blocks) {
            foreach ($blocks as $block) {
                $data[$block['type']] ??= $block['data'];
            }
        }

        return $data;
    }
}
