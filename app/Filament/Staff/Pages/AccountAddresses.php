<?php

namespace App\Filament\Staff\Pages;

use App\Auth\StaffContracts;
use App\ContractEngine\AccountAddresses as Addresses;
use App\Enums\AustralianState;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\ShowsContractArea;
use App\Models\Account;
use App\Models\Contract;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Lunar\Admin\Models\Staff;
use UnitEnum;

/**
 * A contract's branches, sites and sub-agents with their delivery addresses. Staff with
 * "Change delivery addresses" set an address or mark a sub-agent; App\ContractEngine\AccountAddresses
 * checks the permission and the address again.
 */
class AccountAddresses extends Page implements HasTable
{
    use InteractsWithTable;
    use ShowsContractArea;
    use WorksInOneContract;

    public const VIEW_PERMISSION = 'ViewAny:Account';

    protected static ?string $slug = 'delivery-addresses';

    protected static ?string $title = 'Delivery addresses';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    /** Reached from the contract hub. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-map-pin';

    protected static ?int $navigationSort = 8;

    public static function canAccess(): bool
    {
        return self::permits(self::VIEW_PERMISSION);
    }

    public function getSubheading(): ?string
    {
        return $this->contractId === null ? null : $this->contractName().': where orders for each branch, site and sub-agent can be sent.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->contractId === null ? Text::make('No contracts yet. Create a contract first.') : EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [$this->chooseContractAction()];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Account::query()->with('parent'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Account')->description(fn (Account $record): ?string => $record->parent?->name === null ? null : 'Under '.$record->parent->name)->searchable()->sortable(),
                IconColumn::make('is_sub_agent')->label('Sub-agent')->boolean(),
                TextColumn::make('address')
                    ->label('Delivery address')
                    ->state(fn (Account $record): ?string => $record->hasAddress()
                        ? collect([$record->address_recipient, $record->address_line_one, $record->address_line_two, $record->address_suburb, $record->address_state?->value, $record->address_postcode])->filter()->implode(', ')
                        : null)
                    ->placeholder('No address yet')
                    ->wrap(),
            ])
            ->emptyStateHeading('No accounts yet')
            ->emptyStateDescription('Branches and sites are added in the contract builder.')
            ->recordActions([
                Action::make('editAddress')
                    ->label('Edit address')
                    ->icon('heroicon-m-pencil-square')
                    ->authorize(fn (): bool => self::permits(Addresses::PERMISSION))
                    ->modalWidth(Width::Large)
                    ->fillForm(fn (Account $record): array => [
                        'is_sub_agent' => $record->is_sub_agent,
                        ...array_combine(Account::ADDRESS_FIELDS, array_map(fn (string $field): mixed => $record->getAttribute($field) instanceof AustralianState ? $record->address_state?->value : $record->getAttribute($field), Account::ADDRESS_FIELDS)),
                    ])
                    ->schema([
                        Toggle::make('is_sub_agent')->label('This account is a sub-agent')->helperText('Contracts that deliver to the sub-agent send orders for everyone under it here.'),
                        TextInput::make('address_recipient')->label('Recipient')->helperText('The person or team who receives the parcels.')->maxLength(100),
                        TextInput::make('address_line_one')->label('Address line 1')->maxLength(100),
                        TextInput::make('address_line_two')->label('Address line 2')->maxLength(100),
                        TextInput::make('address_suburb')->label('Suburb')->maxLength(60),
                        Select::make('address_state')->label('State')->options(AustralianState::options()),
                        TextInput::make('address_postcode')->label('Postcode')->length(4),
                        TextInput::make('address_phone')->label('Phone')->tel()->maxLength(20),
                        TextInput::make('address_instructions')->label('Delivery instructions')->helperText('For the courier, for example “Leave at reception”.')->maxLength(200),
                    ])
                    ->action(function (Account $record, array $data): void {
                        $by = Filament::auth()->user();

                        if ($by instanceof Staff) {
                            Outcome::run(fn () => app(Addresses::class)->save($record, $data, $by), 'Address saved');
                        }
                    }),
            ]);
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/people/delivery-addresses';
    }

    protected function areaSection(): string
    {
        return 'people';
    }

    protected function areaContract(): ?Contract
    {
        return $this->contractId === null ? null : StaffContracts::query()->find($this->contractId);
    }
}
