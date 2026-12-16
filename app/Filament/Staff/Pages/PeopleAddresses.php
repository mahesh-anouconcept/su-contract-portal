<?php

namespace App\Filament\Staff\Pages;

use App\Auth\StaffContracts;
use App\ContractEngine\PersonAddresses;
use App\Filament\Client\Pages\MyDetails;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\ShowsContractArea;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\PersonAddress;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Lunar\Admin\Models\Staff;
use UnitEnum;

/**
 * A contract's people with their delivery addresses, for Southern Uniforms staff. Staff with
 * "See people's delivery addresses" read them; "Add and change people's delivery addresses"
 * also edits. App\ContractEngine\PersonAddresses checks the permission again on every write.
 */
class PeopleAddresses extends Page implements HasTable
{
    use InteractsWithTable;
    use ShowsContractArea;
    use WorksInOneContract;

    protected static ?string $slug = 'people-addresses';

    protected static ?string $title = 'People’s addresses';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    /** Reached from the contract hub. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-home';

    protected static ?int $navigationSort = 9;

    public static function canAccess(): bool
    {
        return self::permits(PersonAddresses::STAFF_VIEW_PERMISSION);
    }

    public function getSubheading(): ?string
    {
        return $this->contractId === null ? null : $this->contractName().': each person’s own delivery address.';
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
            ->query(fn () => Membership::query()->with(['user', 'account'])->withExists('addresses'))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('user.name')->label('Name')->searchable(),
                TextColumn::make('account.name')->label('Branch'),
                TextColumn::make('default_address')
                    ->label('Default address')
                    ->state(fn (Membership $record): ?string => PersonAddress::query()->where('membership_id', $record->id)->orderByDesc('is_default')->orderBy('id')->first()?->summary())
                    ->placeholder('No address yet')
                    ->wrap(),
            ])
            ->emptyStateHeading('No people yet')
            ->recordActions([
                Action::make('editAddress')
                    ->label('Edit address')
                    ->icon('heroicon-m-pencil-square')
                    ->authorize(fn (): bool => self::permits(PersonAddresses::STAFF_PERMISSION))
                    ->modalWidth(Width::Large)
                    ->fillForm(function (Membership $record): array {
                        $current = self::currentOf($record);

                        return $current === null ? ['label' => 'Home', 'recipient' => $record->user->name] : [
                            ...$current->only([...PersonAddress::FIELDS, 'gnaf_pid']),
                            'state' => $current->state->value,
                        ];
                    })
                    ->schema(MyDetails::formSchema(withDefault: false))
                    ->action(function (Membership $record, array $data): void {
                        $by = Filament::auth()->user();

                        if ($by instanceof Staff) {
                            Outcome::run(fn () => app(PersonAddresses::class)->save($record, self::currentOf($record), $data, $by), 'Address saved');
                        }
                    }),
            ]);
    }

    private static function currentOf(Membership $record): ?PersonAddress
    {
        return PersonAddress::query()->where('membership_id', $record->id)->orderByDesc('is_default')->orderBy('id')->first();
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/people/addresses';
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
