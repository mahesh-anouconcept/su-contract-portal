<?php

namespace App\ContractEngine\Components;

use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\StaffActor;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\FieldGroupControl;
use App\Models\LibraryBlock;
use App\Models\LibraryBlockVersion;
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

    /** The key prefix of the note that a person removed a required group on purpose (see markRemoved). */
    private const REMOVED = 'removed:';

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

    /** @return list<string> the ready-made groups this contract, or the library, has made optional */
    public function optionalComponents(): array
    {
        $own = FieldGroupControl::query()->where('optional', true)->whereNotNull('component')->pluck('component')->all();
        $library = LibraryBlock::query()->where('optional', true)->whereNull('retired_at')->whereNotNull('component')->pluck('component')->all();

        return array_values(array_unique([...$own, ...$library]));
    }

    /**
     * Notes that a person took a field group the engine needs off this contract on purpose, so opening the contract does not put it back.
     * Go live still names it as missing. Adding it again clears the note.
     */
    public function markRemoved(string $component): void
    {
        $row = FieldGroupControl::query()->where('group_key', self::REMOVED.$component)->first() ?? new FieldGroupControl;
        $row->exists || $this->fresh($row, self::REMOVED.$component, $component);
        $row->save();
    }

    public function clearRemoved(string $component): void
    {
        FieldGroupControl::query()->where('group_key', self::REMOVED.$component)->get()->each->delete();
    }

    /** @return list<string> the ready-made groups a person took off this contract on purpose */
    public function removedComponents(): array
    {
        return array_values(FieldGroupControl::query()->where('group_key', 'like', self::REMOVED.'%')->pluck('component')->filter()->all());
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

            $row = FieldGroupControl::query()->where('group_key', $group)->first() ?? new FieldGroupControl;
            $row->exists || $this->fresh($row, $group, $card['component']);

            self::applyControl($row, $control, $on, $card['component'], $staff);

            // The code is spent last, so a refusal above does not use it up.
            if (! $this->stepUp->consume(StaffRoles::GUARD, self::STEP_UP, self::target((int) $contract->getKey(), $group))) {
                throw new ContractRulesRefused('Enter a fresh code from your authenticator app. A code works once, for one field group.');
            }

            $row->created_by ??= $staff->getKey();
            $row->save();
        });
    }

    /** The step-up target for one group of the shared library. */
    public static function libraryTarget(string $slug): string
    {
        return "library-field-group:{$slug}";
    }

    /**
     * Turns one control on or off for a field group of the shared library (the same controls, rules, permission and one-time code as a
     * contract's). A ready-made group gets its library row the first time. A disabled group is not offered to any contract; a contract that
     * already has it keeps it. The screen has confirmed a fresh code for this group (libraryTarget()).
     *
     * @throws ContractRulesRefused
     */
    public function setLibrary(Staff $by, string $slug, string $control, bool $on): void
    {
        DB::transaction(function () use ($by, $slug, $control, $on): void {
            $staff = StaffActor::require($by, self::PERMISSION);
            $block = app(ComponentLibrary::class)->blockFor($slug);

            self::applyControl($block, $control, $on, $block->component, $staff);

            if (! $this->stepUp->consume(StaffRoles::GUARD, self::STEP_UP, self::libraryTarget($slug))) {
                throw new ContractRulesRefused('Enter a fresh code from your authenticator app. A code works once, for one field group.');
            }

            $block->save();
        });
    }

    /**
     * A locked library group refuses changes by anyone but the person who locked it.
     *
     * @throws ContractRulesRefused
     */
    public static function assertLibraryEditable(LibraryBlock $block, Staff $by): void
    {
        if ($block->locked && $block->locked_by !== (int) $by->getKey()) {
            throw new ContractRulesRefused('This field group is locked. Only the person who locked it can change it.');
        }
    }

    /**
     * What the Field groups screen shows for one library entry: who made it and when, and its controls. `can` is whether the person
     * holds the control permission; every change checks it again.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    public function libraryControls(array $entry, bool $canControl, Staff $by): array
    {
        $block = $entry['kind'] === 'ready'
            ? LibraryBlock::query()->where('component', $entry['key'])->whereNull('retired_at')->first()
            : LibraryBlock::query()->whereKey($entry['id'])->first();
        $first = $entry['kind'] === 'library' && $block !== null ? LibraryBlockVersion::query()->where('library_block_id', $block->getKey())->orderBy('number')->first() : null;
        $ids = array_values(array_filter([$block?->locked_by, $first?->created_by]));
        $names = $ids === [] ? [] : Staff::query()->whereIn('id', $ids)->get()->mapWithKeys(fn (Staff $staff): array => [$staff->getKey() => trim($staff->first_name.' '.$staff->last_name)])->all();
        $component = $entry['kind'] === 'ready' ? $entry['key'] : null;
        $optional = $block !== null && $block->optional;

        return [
            'can' => $canControl,
            'builtIn' => $entry['kind'] === 'ready',
            'createdBy' => $first?->created_by === null ? null : ($names[$first->created_by] ?? null),
            'createdOn' => $block?->created_at?->timezone('Australia/Sydney')->format('d/m/Y'),
            'groupLocked' => $block !== null && $block->locked,
            'lockedByMe' => $block !== null && $block->locked && $block->locked_by === (int) $by->getKey(),
            'lockedBy' => $block?->locked_by === null ? null : ($names[$block->locked_by] ?? null),
            'disabled' => $block !== null && $block->disabled,
            'required' => self::canBeRequired($component) ? ! $optional : null,
            'requiredWhy' => self::optionalWhy($component),
        ];
    }

    /**
     * Applies one control to a row that holds locked, locked_by, disabled and optional: a contract's FieldGroupControl or a LibraryBlock.
     *
     * @throws ContractRulesRefused
     */
    private static function applyControl(FieldGroupControl|LibraryBlock $row, string $control, bool $on, ?string $component, Staff $staff): void
    {
        if (! in_array($control, self::CONTROLS, true)) {
            throw new ContractRulesRefused('That control doesn’t exist.');
        }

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
            if (! self::canBeRequired($component)) {
                throw new ContractRulesRefused('Only a field group every contract needs can be made optional.');
            }

            $why = self::optionalWhy($component);

            if ($why !== null) {
                throw new ContractRulesRefused($why);
            }

            // "Required on" is the normal state: the control is "optional" when Required is off.
            $row->optional = ! $on;
        }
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

        $maker = $this->contractMaker($contract);

        $off = LibraryBlock::query()->where('disabled', true)->whereNull('retired_at')->get();
        $offComponents = $off->pluck('component')->filter()->all();
        $offIds = $off->pluck('id')->all();

        foreach ($board['cards'] as $at => $card) {
            $row = $rows[$card['id']] ?? null;
            $optional = $row !== null && $row->optional;
            $why = self::optionalWhy($card['component']);
            $made = $row?->created_by === null ? $maker : ($names[$row->created_by] ?? null);
            $created = $row !== null ? $row->created_at : $contract?->created_at;
            $when = $created?->timezone('Australia/Sydney')->format('d/m/Y');

            $board['cards'][$at]['locked'] = $card['locked'] && ! $optional;
            $board['cards'][$at]['control'] = [
                'can' => $canControl && $card['derived'] !== true,
                'groupLocked' => $row !== null && $row->locked,
                'lockedByMe' => $row !== null && $row->locked && $row->locked_by === (int) $by->getKey(),
                'lockedBy' => $row?->locked_by === null ? null : ($names[$row->locked_by] ?? null),
                'disabled' => $row !== null && $row->disabled,
                'libraryDisabled' => in_array($card['component'], $offComponents, true) || in_array((int) $card['source'], $offIds, true),
                'required' => self::canBeRequired($card['component']) ? ! $optional : null,
                'requiredWhy' => $why,
                'createdBy' => $made,
                'createdOn' => $when,
                'withContract' => $row?->created_by === null && $maker === null,
            ];
        }

        return $board;
    }

    /** Who made the contract, from the audit row written when it was made (a contract made by the system has no person). */
    private function contractMaker(?Contract $contract): ?string
    {
        if ($contract === null) {
            return null;
        }

        $audit = Audit::query()->where('auditable_type', $contract->getMorphClass())->where('auditable_id', $contract->getKey())->where('event', 'created')->orderBy('id')->first();
        $who = $audit?->getAttribute('user_id');
        $staff = $audit === null || $who === null || $audit->getAttribute('user_type') !== (new Staff)->getMorphClass() ? null : Staff::query()->find($who);

        return $staff === null ? null : trim($staff->first_name.' '.$staff->last_name);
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
