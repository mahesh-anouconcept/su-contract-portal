<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\AllowanceRules;
use App\Allowances\StaffActor;
use App\Filament\Outcome;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Staff\Cents;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Utilities\Get;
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

    protected static ?string $navigationLabel = 'Allowance set-up';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    /** Reached from the contract hub. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-adjustments-horizontal';

    protected static ?int $navigationSort = 12;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), StaffActor::SET_UP);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components($this->contractId === null ? $this->noContractContent() : [EmbeddedTable::make()]);
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            $this->chooseContractAction(),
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

    private function groupAction(?string $name): Action
    {
        return Action::make($name ?? 'newGroup')
            ->label($name === null ? 'New group' : 'Edit')
            ->icon($name === null ? 'heroicon-m-plus' : 'heroicon-m-pencil-square')
            ->modalWidth(Width::Large)
            ->fillForm(fn (?AllowanceGroup $record): array => $record === null ? ['unit' => AllowanceGroup::ITEMS] : ['unit' => $record->unit, 'name' => $record->name, 'products' => $record->products->pluck('product_id')->all()])
            ->schema([
                Select::make('unit')->label('Counted in')->options(['items' => 'Items', 'money' => 'Money (dollars, GST included)'])->required()->live()
                    ->disabled(fn (?AllowanceGroup $record): bool => $record !== null)->dehydrated(fn (?AllowanceGroup $record): bool => $record === null)
                    ->helperText('A contract has one money limit. It covers every product.'),
                TextInput::make('name')->label('Name')->helperText('What is counted, for example “Tops”, or “Spending limit”.')->required()->maxLength(60),
                Select::make('products')->label('Products that count against it')->multiple()->searchable()
                    ->visible(fn (Get $get, ?AllowanceGroup $record): bool => ($record->unit ?? $get('unit')) !== AllowanceGroup::MONEY)
                    ->options(fn (): array => self::productOptions())
                    ->in(fn (): array => array_keys(self::productOptions())),
            ])
            ->action(fn (?AllowanceGroup $record, array $data) => Outcome::run(
                fn () => app(AllowanceRules::class)->saveGroup(
                    $record, (string) $data['name'], array_map('intval', $data['products'] ?? []), self::actor(),
                    $record->unit ?? (string) ($data['unit'] ?? AllowanceGroup::ITEMS),
                ),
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
                ->map(fn (AllowanceRule $rule): array => [...$rule->only(['kind', 'quantity', ...AllowanceRule::DIMENSIONS]), 'amount' => $rule->amount_cents === null ? null : Cents::decimal($rule->amount_cents)])->values()->all()])
            ->schema(fn (AllowanceGroup $record): array => [
                Repeater::make('rules')->label('Rules')->columns(6)->defaultItems(0)->schema([
                    Select::make('kind')->label('Kind')->required()->options([AllowanceRule::STARTER => 'Starter', AllowanceRule::REPLACEMENT => 'Each period']),
                    $record->isMoney()
                        ? TextInput::make('amount')->label('Dollars (GST included)')->required()->regex('/^\d{1,7}(\.\d{1,2})?$/')->placeholder('250.00')
                        : TextInput::make('quantity')->label('Items')->required()->integer()->minValue(0)->maxValue(999),
                    TextInput::make('department')->label('Department')->maxLength(60),
                    TextInput::make('employment_type')->label('Employment type')->maxLength(60),
                    TextInput::make('job_role')->label('Job role')->maxLength(60),
                    Select::make('account_id')->label('Site')->options(fn (): array => Account::query()->orderBy('name')->pluck('name', 'id')->all()),
                ]),
            ])
            ->action(fn (AllowanceGroup $record, array $data) => Outcome::run(
                fn () => app(AllowanceRules::class)->saveRules($record, array_map(
                    // Dollars typed on the screen become integer cents here, on the server, by string arithmetic.
                    fn (array $rule): array => $record->isMoney() ? [...array_diff_key($rule, ['amount' => 1]), 'amount_cents' => Cents::fromDollars((string) ($rule['amount'] ?? ''))] : $rule,
                    array_values($data['rules'] ?? []),
                ), self::actor()),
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

        return ($rule->kind === AllowanceRule::STARTER ? 'Starter: ' : 'Each period: ').($rule->amount_cents === null ? $rule->quantity : Cents::format($rule->amount_cents)).' for '.($who === '' ? 'everyone' : $who);
    }
}
