<?php

namespace App\ContractEngine\Components;

use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\StaffActor;
use App\Models\Contract;
use App\Models\FieldGroupControl;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Field group controls (plan piece 10) for the contract in context: who made a group and when, Lock, Disable and Required on or off.
 *
 * - Each change needs the field group control permission (re-read here) and a fresh one-time code the screen confirmed for
 *   STEP_UP and this group (target()), which this class consumes once. It runs under the contract lock and is audited (FieldGroupControl).
 * - A locked group is changed only by the person who locked it; anyone else is refused (assertEditable).
 * - Required off is offered only where the engine has a safe default for the group; a group the engine cannot run without keeps its
 *   switch greyed (optionalWhy).
 * - Controls belong to one contract: every read and write goes through the contract scope, and a group the contract does not hold is refused.
 */
final class FieldGroupControls
{
    public const PERMISSION = 'Control:FieldGroup';

    public const STEP_UP = 'control-field-group';

    public const CONTROLS = ['lock', 'disable', 'required'];

    public function __construct(private readonly ContractContext $context, private readonly ContractBoards $boards, private readonly StepUp $stepUp) {}

    /** The step-up target for one group of the contract in context. */
    public static function target(int $contractId, string $group): string
    {
        return "field-group:{$contractId}:{$group}";
    }

    /**
     * Every control row of the contract in context, by group.
     *
     * @return array<string, FieldGroupControl>
     */
    public function all(): array
    {
        return FieldGroupControl::query()->get()->keyBy('group_key')->all();
    }

    /** @return list<string> the ready-made groups this contract has made optional */
    public function optionalComponents(): array
    {
        return FieldGroupControl::query()->where('optional', true)->whereNotNull('component')->pluck('component')->values()->all();
    }

    /** Why a group's Required switch is greyed, or null when it can be changed (or does not apply). */
    public static function optionalWhy(?string $component): ?string
    {
        $definition = ComponentCatalogue::find($component);

        if ($definition === null || ! $definition['required']) {
            return null;
        }

        return $definition['defaults'] === null ? 'The portal cannot run without this field group, and it has no safe default, so it stays required.' : null;
    }

    /** Does the Required switch apply to this group at all? (Only a ready-made group every contract needs.) */
    public static function canBeRequired(?string $component): bool
    {
        return (ComponentCatalogue::find($component)['required'] ?? false) === true;
    }

    /** Records who made a group and when. Called after a group is added, with the person who added it. */
    public function recordCreated(string $group, ?string $component, Staff $by): void
    {
        $row = FieldGroupControl::query()->where('group_key', $group)->first() ?? new FieldGroupControl;
        $row->exists || $this->fresh($row, $group, $component);
        $row->created_by ??= $by->getKey();
        $row->save();
    }

    /**
     * Turns one control on or off. The screen has confirmed a fresh code for this group (STEP_UP).
     *
     * @throws ContractRulesRefused
     */
    public function set(Staff $by, string $group, string $control, bool $on): void
    {
        DB::transaction(function () use ($by, $group, $control, $on): void {
            $staff = StaffActor::require($by, self::PERMISSION);
            $contract = Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();
            $card = $this->card($group);

            if (! in_array($control, self::CONTROLS, true)) {
                throw new ContractRulesRefused('That control doesn’t exist.');
            }

            $row = FieldGroupControl::query()->where('group_key', $group)->first() ?? new FieldGroupControl;
            $row->exists || $this->fresh($row, $group, $card['component']);

            if ($control === 'lock') {
                // Only the person who locked a group takes the lock off.
                if (! $on && $row->locked && $row->locked_by !== null && $row->locked_by !== (int) $staff->getKey()) {
                    throw new ContractRulesRefused('Only the person who locked this field group can unlock it.');
                }

                $row->locked = $on;
                $row->locked_by = $on ? $staff->getKey() : null;
            } elseif ($control === 'disable') {
                $row->disabled = $on;
            } else {
                if (! self::canBeRequired($card['component'])) {
                    throw new ContractRulesRefused('Only a field group every contract needs can be made optional.');
                }

                $why = self::optionalWhy($card['component']);

                if ($why !== null) {
                    throw new ContractRulesRefused($why);
                }

                // "Required on" is the normal state: the control is "optional" when Required is off.
                $row->optional = ! $on;
            }

            // The code is spent last, so a refusal above does not use it up.
            if (! $this->stepUp->consume(StaffRoles::GUARD, self::STEP_UP, self::target((int) $contract->getKey(), $group))) {
                throw new ContractRulesRefused('Enter a fresh code from your authenticator app. A code works once, for one field group.');
            }

            $row->created_by ??= $staff->getKey();
            $row->save();
        });
    }

    /**
     * The board with each group's controls added (`control`), for the screen. A group made optional is no longer shown as required.
     * `canControl` is whether the person holds the control permission; the controls are only drawn for them, and every change checks it again.
     *
     * @param  array<string, mixed>  $board
     * @return array<string, mixed>
     */
    public function decorate(array $board, bool $canControl, Staff $by): array
    {
        $rows = $this->all();
        $contract = Contract::query()->whereKey($this->context->id())->first();
        $ids = array_values(array_filter(array_unique(array_merge(...array_map(fn (FieldGroupControl $row): array => [$row->created_by, $row->locked_by], array_values($rows))) ?: [])));
        $names = $ids === [] ? [] : Staff::query()->whereIn('id', $ids)->get()->mapWithKeys(fn (Staff $staff): array => [$staff->getKey() => trim($staff->first_name.' '.$staff->last_name)])->all();

        foreach ($board['cards'] as $at => $card) {
            $row = $rows[$card['id']] ?? null;
            $optional = $row !== null && $row->optional;
            $why = self::optionalWhy($card['component']);
            $made = $row?->created_by === null ? null : ($names[$row->created_by] ?? null);
            $created = $row !== null ? $row->created_at : $contract?->created_at;
            $when = $created?->timezone('Australia/Sydney')->format('d/m/Y');

            $board['cards'][$at]['locked'] = $card['locked'] && ! $optional;
            $board['cards'][$at]['control'] = [
                'can' => $canControl && $card['derived'] !== true,
                'groupLocked' => $row !== null && $row->locked,
                'lockedByMe' => $row !== null && $row->locked && $row->locked_by === (int) $by->getKey(),
                'lockedBy' => $row?->locked_by === null ? null : ($names[$row->locked_by] ?? null),
                'disabled' => $row !== null && $row->disabled,
                'required' => self::canBeRequired($card['component']) ? ! $optional : null,
                'requiredWhy' => $why,
                'createdBy' => $made,
                'createdOn' => $when,
                'withContract' => $row?->created_by === null,
            ];
        }

        return $board;
    }

    /**
     * A locked group refuses every change by anyone but the person who locked it.
     *
     * @throws ContractRulesRefused
     */
    public function assertEditable(string $group, Staff $by): void
    {
        $row = FieldGroupControl::query()->where('group_key', $group)->first();

        if ($row !== null && $row->locked && $row->locked_by !== (int) $by->getKey()) {
            throw new ContractRulesRefused('This field group is locked. Only the person who locked it can change it.');
        }
    }

    /**
     * The card of this contract for a group key (its stored key). A derived card (not stored yet) or a card of another contract is refused.
     *
     * @return array{id: string, component: string|null, name: string}
     *
     * @throws ContractRulesRefused
     */
    private function card(string $group): array
    {
        foreach ($this->boards->board(false)['cards'] as $card) {
            if ($card['id'] === $group && $card['derived'] !== true) {
                return ['id' => $card['id'], 'component' => $card['component'], 'name' => $card['name']];
            }
        }

        throw new ContractRulesRefused('That field group isn’t in this contract.');
    }

    private function fresh(FieldGroupControl $row, string $group, ?string $component): void
    {
        $row->group_key = $group;
        $row->component = $component;
    }
}
