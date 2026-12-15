<?php

namespace App\ContractEngine;

use App\Enums\ContractGroup;
use App\Models\AllowanceRule;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\UserInvitation;

/**
 * What "Review and publish" shows, read from the saved draft only (it never writes): the checklist by group, the contract in
 * plain words, the spend-safety warning, the next version number, a scheduled version that a publish would replace, and
 * the invitations a first publish releases. Call it with the contract's context set.
 *
 * @phpstan-import-type State from ContractGroups
 */
final class ContractReview
{
    public function __construct(private readonly ContractGroups $groups) {}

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
                'line' => $state['summary'],
                'reasons' => array_values(array_unique(array_column($state['items'], 'reason'))),
            ];
        }

        return $rows;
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
