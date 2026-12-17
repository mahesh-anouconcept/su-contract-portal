<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * How deep the client's account tree may go, how many branches and people it may hold, and who signs in and orders.
 * StructureLimits enforces it on the server; this class only describes and checks the settings.
 * "Who signs in and orders?" is asked only here (plan 1b, piece 2). Its value is the who_orders answer (people, others, both): the
 * publisher copies it into the version's who_can_order block, which the order rules read. "Others" means only managers sign in, and
 * staff are added without a sign-in and ordered for. A block saved before the question existed has no value: it is filled from the
 * contract's Who can order when an editor opens the contract (RequiredFieldGroups::ensure).
 * A contract with no such block has no limits, so every contract made before it keeps working.
 * An empty number means "no limit".
 */
final class StructureLimitsBlock extends Block
{
    public const TYPE = 'structure_limits';

    public const MAX_LEVELS = 5;

    public const DEFAULT_NAMES = ['Head office', 'Region', 'Branch', 'Site', 'Team'];

    public const WHO_ORDERS = 'who_orders';

    /** The one "who signs in and orders" question, keyed by the who_orders answer (WhoOrders). */
    public const WHO_SIGNS_IN = [
        'people' => 'Everyone orders for themselves',
        'others' => 'Only managers, for their staff',
        'both' => 'Both',
    ];

    /** What each answer means and does, shown in its (i) tooltip. */
    public const WHO_SIGNS_IN_TIPS = [
        'people' => 'Every person has their own sign-in and orders for themselves. Managers do not order for others.',
        'others' => 'Staff get no sign-in. Managers order for them, and staff can’t pay by card.',
        'both' => 'People can order for themselves, and managers can also order for their staff.',
    ];

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return 'Structure and limits';
    }

    public function description(): string
    {
        return 'How the client is organised, who signs in and orders, and how many branches and people it can have. Leave a number empty for no limit.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::PeopleAccounts;
    }

    public function singleton(): bool
    {
        return true;
    }

    /** Finished once "Who signs in and orders?" is answered: nothing guesses it. */
    public function isComplete(array $data): bool
    {
        return is_string($data[self::WHO_ORDERS] ?? null) && isset(self::WHO_SIGNS_IN[$data[self::WHO_ORDERS]]);
    }

    public function rules(): array
    {
        return [
            'levels' => ['required', 'integer', 'min:1', 'max:'.self::MAX_LEVELS],
            'level_names' => ['nullable', 'array', 'max:'.self::MAX_LEVELS],
            'level_names.*' => ['nullable', 'string', 'max:30'],
            'clients_add_branches' => ['required', 'boolean'],
            'max_branches' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'max_users' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_users_per_branch' => ['nullable', 'integer', 'min:1', 'max:100000'],
            self::WHO_ORDERS => ['nullable', Rule::in(array_keys(self::WHO_SIGNS_IN))],
        ];
    }

    public function attributes(): array
    {
        return [
            'levels' => 'number of levels', 'max_branches' => 'maximum branches', 'max_users' => 'maximum users',
            'max_users_per_branch' => 'maximum users per branch', 'level_names.*' => 'level name', self::WHO_ORDERS => 'who signs in and orders',
        ];
    }

    protected function normalise(array $data): array
    {
        $names = array_values((array) ($data['level_names'] ?? []));
        $data['level_names'] = [];

        for ($i = 0; $i < (int) $data['levels']; $i++) {
            $name = trim((string) ($names[$i] ?? ''));
            $data['level_names'][] = $name === '' ? self::DEFAULT_NAMES[$i] : $name;
        }

        foreach (['max_branches', 'max_users', 'max_users_per_branch'] as $key) {
            $data[$key] ??= null;
        }

        return $data;
    }

    public function check(array $data): void
    {
        if ($data['max_users'] !== null && $data['max_users_per_branch'] !== null && $data['max_users_per_branch'] > $data['max_users']) {
            throw ValidationException::withMessages(['max_users_per_branch' => 'The most users in one branch can’t be more than the most users in the whole contract.']);
        }
    }

    public function fields(): array
    {
        return [
            Radio::make(self::WHO_ORDERS)->label('Who signs in and orders?')->options(OptionHints::options(self::WHO_SIGNS_IN, self::WHO_SIGNS_IN_TIPS))->default('both')->required()
                ->hintIcon('heroicon-o-information-circle', 'Asked only here. With only managers, staff have no sign-in: they are added without one and the managers order for them. It also decides whether the main admin may order for other people.'),
            Select::make('levels')->label('Number of levels')->options(array_combine(range(1, self::MAX_LEVELS), array_map(fn (int $n): string => "{$n} levels (1–5)", range(1, self::MAX_LEVELS))))
                ->default(self::MAX_LEVELS)->required()->live()->selectablePlaceholder(false)
                ->hintIcon('heroicon-o-information-circle', tooltip: 'How many layers of accounts the client can build, from head office down. Level 1 is the top.'),
            Grid::make(['default' => 2, 'md' => self::MAX_LEVELS])->schema(array_map(fn (int $n): TextInput => TextInput::make('level_names.'.($n - 1))->label("Level {$n} name")->default(self::DEFAULT_NAMES[$n - 1])->maxLength(30)
                ->visible(fn (callable $get): bool => (int) $get('levels') >= $n), range(1, self::MAX_LEVELS))),
            Toggle::make('clients_add_branches')->label('Client admins may add branches')->default(true)->hintIcon('heroicon-o-information-circle', tooltip: 'Off means only Southern Uniforms can add a branch.'),
            TextInput::make('max_branches')->label('Maximum branches')->integer()->minValue(1)->maxValue(10000)->suffix('branches')->hintIcon('heroicon-o-information-circle', tooltip: 'Nobody can go past this. Leave empty for no limit. Lowering a limit never removes anyone: people already added keep working, but nobody can add more until the count drops.'),
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('max_users')->label('Maximum users (whole contract)')->integer()->minValue(1)->maxValue(100000)->suffix('users')->hintIcon('heroicon-o-information-circle', tooltip: 'Everyone with a sign-in, in every branch.'),
                TextInput::make('max_users_per_branch')->label('Maximum users per branch (optional)')->integer()->minValue(1)->maxValue(100000)->suffix('per branch')->hintIcon('heroicon-o-information-circle', tooltip: 'Stops one branch using up the whole limit.'),
            ]),
        ];
    }
}
