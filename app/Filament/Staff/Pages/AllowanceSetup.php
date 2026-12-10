<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\AllowanceRules;
use App\Allowances\StaffActor;
use App\Filament\Outcome;
use App\Lunar\Models\ContractProduct;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use App\Models\AllowanceSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Lunar\Models\Product;
use Override;
use UnitEnum;

/**
 * A contract's allowance set-up: when periods reset, the groups (what is counted, and which
 * products count) and the rules (who gets how many). Saving a group's rules publishes them;
 * AllowanceRules refuses a set where two rules could tie. Task 8's contract builder block will
 * write the same tables through the same class.
 */
class AllowanceSetup extends Page implements HasTable
{
    use InStaffContract;
    use InteractsWithTable;
    use StaffAllowanceActor;

    protected static ?string $slug = 'allowances/setup';

    protected static ?string $title = 'Allowance set-up';

    protected static ?string $navigationLabel = 'Set-up';

    protected static string|UnitEnum|null $navigationGroup = 'Allowances';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), StaffActor::SET_UP);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components($this->contractId === null ? [] : [EmbeddedTable::make()]);
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            $this->chooseContractAction(),
            $this->settingsAction()->visible(fn (): bool => $this->contractId !== null),
            $this->groupAction(null)->visible(fn (): bool => $this->contractId !== null),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => AllowanceGroup::query()->with(['products', 'rules']))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Group'),
                TextColumn::make('products')->label('Products that count')->badge()->color('gray')
                    ->state(fn (AllowanceGroup $record): array => Product::query()->whereIn('id', $record->products->pluck('product_id'))->get()
                        ->map(fn (Product $product): string => (string) $product->translateAttribute('name'))->all()),
                TextColumn::make('rules')->label('Rules')->listWithLineBreaks()
                    ->state(fn (AllowanceGroup $record): array => $record->rules->sortBy('id')->map(fn (AllowanceRule $rule): string => self::describe($rule))->values()->all()),
            ])
            ->emptyStateHeading('No allowance groups yet')
            ->emptyStateDescription('Add one with “New group”, for example “Tops”.')
            ->recordActions([
                $this->groupAction('edit'),
                $this->rulesAction(),
                Action::make('delete')->label('Delete')->icon('heroicon-m-trash')->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Only a group nobody has an allowance in yet can be deleted.')
                    ->action(fn (AllowanceGroup $record) => Outcome::run(fn () => app(AllowanceRules::class)->deleteGroup($record, self::actor()), 'Group deleted')),
            ]);
    }

    private function settingsAction(): Action
    {
        return Action::make('settings')
            ->label('Reset settings')
            ->icon('heroicon-m-calendar-days')
            ->color('gray')
            ->modalWidth(Width::Large)
            ->fillForm(function (): array {
                $settings = AllowanceSettings::current();

                return [
                    'reset_basis' => $settings->reset_basis,
                    'anchor_date' => $settings->anchor_date?->toDateString(),
                    'period_months' => $settings->period_months,
                    'cover_window_days' => $settings->cover_window_days,
                ];
            })
            ->schema([
                Select::make('reset_basis')->label('Allowances reset on')->required()->live()
                    ->options([AllowanceSettings::ANNIVERSARY => 'Each person’s start-date anniversary', AllowanceSettings::FIXED_DATE => 'A fixed date for everyone']),
                DatePicker::make('anchor_date')->label('Periods start from')->native(false)
                    ->visible(fn ($get): bool => $get('reset_basis') === AllowanceSettings::FIXED_DATE)
                    ->required(fn ($get): bool => $get('reset_basis') === AllowanceSettings::FIXED_DATE),
                Select::make('period_months')->label('Each period lasts')->required()
                    ->options(collect(AllowanceSettings::PERIODS)->mapWithKeys(fn (int $months): array => [$months => "{$months} months"])->all()),
                TextInput::make('cover_window_days')->label('Cover window (days after delivery)')->required()->integer()->minValue(0)->maxValue(365),
            ])
            ->action(fn (array $data) => Outcome::run(fn () => app(AllowanceRules::class)->saveSettings(
                (string) $data['reset_basis'],
                filled($data['anchor_date'] ?? null) ? substr((string) $data['anchor_date'], 0, 10) : null,
                (int) $data['period_months'],
                (int) $data['cover_window_days'],
                self::actor(),
            ), 'Settings saved'));
    }

    private function groupAction(?string $name): Action
    {
        return Action::make($name ?? 'newGroup')
            ->label($name === null ? 'New group' : 'Edit')
            ->icon($name === null ? 'heroicon-m-plus' : 'heroicon-m-pencil-square')
            ->modalWidth(Width::Large)
            ->fillForm(fn (?AllowanceGroup $record): array => $record === null ? [] : ['name' => $record->name, 'products' => $record->products->pluck('product_id')->all()])
            ->schema([
                TextInput::make('name')->label('Name')->helperText('What is counted, for example “Tops”.')->required()->maxLength(60),
                Select::make('products')->label('Products that count against it')->multiple()->searchable()
                    ->options(fn (): array => self::productOptions())
                    ->in(fn (): array => array_keys(self::productOptions())),
            ])
            ->action(fn (?AllowanceGroup $record, array $data) => Outcome::run(
                fn () => app(AllowanceRules::class)->saveGroup($record, (string) $data['name'], array_map('intval', $data['products'] ?? []), self::actor()),
                'Group saved',
            ));
    }

    private function rulesAction(): Action
    {
        return Action::make('rules')
            ->label('Rules')
            ->icon('heroicon-m-list-bullet')
            ->modalHeading(fn (AllowanceGroup $record): string => "Rules for {$record->name}")
            ->modalDescription('Leave a field empty to match anyone. The most specific matching rule applies; a rule with every field empty is the contract default.')
            ->modalSubmitActionLabel('Publish rules')
            ->modalWidth(Width::FiveExtraLarge)
            ->fillForm(fn (AllowanceGroup $record): array => ['rules' => $record->rules->sortBy('id')
                ->map(fn (AllowanceRule $rule): array => $rule->only(['kind', 'quantity', ...AllowanceRule::DIMENSIONS]))->values()->all()])
            ->schema([
                Repeater::make('rules')->label('Rules')->columns(6)->defaultItems(0)->schema([
                    Select::make('kind')->label('Kind')->required()->options([AllowanceRule::STARTER => 'Starter', AllowanceRule::REPLACEMENT => 'Each period']),
                    TextInput::make('quantity')->label('Items')->required()->integer()->minValue(0)->maxValue(999),
                    TextInput::make('department')->label('Department')->maxLength(60),
                    TextInput::make('employment_type')->label('Employment type')->maxLength(60),
                    TextInput::make('job_role')->label('Job role')->maxLength(60),
                    Select::make('account_id')->label('Site')->options(fn (): array => Account::query()->orderBy('name')->pluck('name', 'id')->all()),
                ]),
            ])
            ->action(fn (AllowanceGroup $record, array $data) => Outcome::run(
                fn () => app(AllowanceRules::class)->saveRules($record, array_values($data['rules'] ?? []), self::actor()),
                'Rules published',
            ));
    }

    /** @return array<int, string> */
    private static function productOptions(): array
    {
        $ids = ContractProduct::query()->pluck('product_id');

        return Product::query()->whereIn('id', $ids)->get()
            ->mapWithKeys(fn (Product $product): array => [$product->getKey() => (string) $product->translateAttribute('name')])->all();
    }

    private static function describe(AllowanceRule $rule): string
    {
        $who = collect(['department', 'employment_type', 'job_role'])->map(fn (string $dimension) => $rule->getAttribute($dimension))
            ->push($rule->account?->name)->filter()->implode(', ');

        return ($rule->kind === AllowanceRule::STARTER ? 'Starter: ' : 'Each period: ').$rule->quantity.' for '.($who === '' ? 'everyone' : $who);
    }
}
