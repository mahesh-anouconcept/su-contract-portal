<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\ContractEngine\Blocks\WhoCanOrderBlock;
use App\ContractEngine\Blocks\WhoPaysBlock;
use App\Enums\ContractGroup;
use App\Lunar\Models\ContractProduct;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\Membership;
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
            'accounts' => $this->accountsLine($data),
            'people' => $this->peopleLine(),
            'catalogue' => ($products = ContractProduct::query()->where('contract_id', $this->context->id())->count()).' '.($products === 1 ? 'product' : 'products'),
            'ordering' => implode(' · ', array_filter([isset($data['who_can_order']['who_orders']) ? (WhoCanOrderBlock::OPTIONS[$data['who_can_order']['who_orders']] ?? null) : null, isset($data['approval']['mode']) ? ($data['approval']['mode'] === 'none' ? 'no approvals' : 'approvals on') : null])),
            'payment' => isset($data['who_pays']['payer_model']) ? (WhoPaysBlock::MODELS[$data['who_pays']['payer_model']] ?? '') : '',
            'delivery' => $this->deliveryLine((array) ($data['delivery']['destinations'] ?? [])),
            'returns' => isset($data['returns']['return_days']) ? ((int) $data['returns']['return_days'] === 0 ? 'No returns' : (int) $data['returns']['return_days'].' days · '.$count('returns', 'reasons').' reasons') : '',
            'invoicing' => isset($data['invoice_schedule']['billing_cycle_days']) ? 'Every '.(int) $data['invoice_schedule']['billing_cycle_days'].' days' : '',
            default => '',
        };

        return $line === '' ? $fallback : $line;
    }

    /** "1 head office · 2 branches · within limits", with the contract's own level names. */
    private function accountsLine(array $data): string
    {
        $names = StructureLimits::from($data['structure_limits'] ?? null)['level_names'] ?: StructureLimitsBlock::DEFAULT_NAMES;
        $accounts = Account::query()->get(['id', 'parent_id']);
        $depth = [];
        $level = function (Account $account) use (&$level, $accounts): int {
            return $account->parent_id === null ? 0 : 1 + $level($accounts->firstWhere('id', $account->parent_id) ?? $account);
        };

        foreach ($accounts as $account) {
            $depth[$level($account)] = ($depth[$level($account)] ?? 0) + 1;
        }

        ksort($depth);
        $parts = [];

        foreach ($depth as $i => $n) {
            $name = mb_strtolower($names[$i] ?? 'level '.($i + 1));
            $parts[] = $n.' '.($n === 1 ? $name : $name.'s');
        }

        $usage = app(StructureLimits::class)->usage();
        $over = ($usage['max_branches'] !== null && $usage['branches'] > $usage['max_branches']) || ($usage['max_users'] !== null && $usage['users'] > $usage['max_users']);
        $parts[] = $over ? 'over the limit' : 'within limits';

        return implode(' · ', $parts);
    }

    private function peopleLine(): string
    {
        $people = Membership::query()->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')->count();
        $held = $this->invitesToSend();

        return $people.' '.($people === 1 ? 'person' : 'people').' · '.$held.' '.($held === 1 ? 'invite' : 'invites').' held';
    }

    /** @param array<mixed> $destinations */
    private function deliveryLine(array $destinations): string
    {
        $to = array_filter([in_array('branch', $destinations, true) ? 'each person’s branch' : null, in_array('sub_agent', $destinations, true) ? 'the sub-agent’s address' : null]);
        $line = $to === [] ? '' : 'To '.implode(' or ', $to);

        return implode(' · ', array_filter([$line, in_array('person', $destinations, true) ? 'home delivery allowed' : null]));
    }

    /** @return list<string> */
    public function words(?string $clientName): array
    {
        $lines = ContractFlowSummary::lines($this->parts(), $clientName);
        $allowance = [];

        foreach (AllowanceGroup::query()->with('rules')->orderBy('name')->get() as $group) {
            $starter = (int) $group->rules->where('kind', 'starter')->sum('quantity');
            $replacement = (int) $group->rules->where('kind', 'replacement')->sum('quantity');
            $months = (int) ($this->blockData()['allowance']['period_months'] ?? 12);
            $period = $months === 12 ? 'a year' : 'every '.$months.' months';
            $text = array_filter([$starter > 0 ? $starter.' starter '.($starter === 1 ? 'item' : 'items') : null, $replacement > 0 ? ($starter > 0 ? 'then ' : '').$replacement.' '.$period.' from their start anniversary' : null]);

            if ($text !== []) {
                $allowance[] = $group->name.' get '.implode(', ', $text).'.';
            }
        }

        array_splice($lines, 1, 0, $allowance);

        return $lines;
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
