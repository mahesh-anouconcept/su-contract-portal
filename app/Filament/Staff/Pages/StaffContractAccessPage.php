<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContractGrants;
use App\Auth\StaffContracts;
use App\Auth\StaffRoles;
use App\Filament\Outcome;
use App\Models\StaffContractAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;
use Override;
use UnitEnum;

/**
 * Which contracts each staff member may see (super admin only). A person is limited by default and
 * sees nothing until the super admin picks contracts; "all contracts" lifts the limit. The service
 * checks the super admin again and audits the change.
 */
class StaffContractAccessPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'staff-contract-access';

    protected static ?string $title = 'Staff contract access';

    protected static ?string $navigationLabel = 'Contract access';

    protected static string|UnitEnum|null $navigationGroup = 'Admin';

    /** Reached from the contract hub. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?int $navigationSort = 7;

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return PanelAccess::isActiveSuperAdmin($user) && $user->can(StaffContractGrants::PERMISSION);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Staff::query()->whereNotNull('activated_at')->whereNull('deactivated_at'))
            ->defaultSort('first_name')
            ->columns([
                TextColumn::make('first_name')->label('Name')->state(fn (Staff $record): string => $record->full_name)->searchable(['first_name', 'last_name']),
                TextColumn::make('email')->label('Email')->searchable(),
                TextColumn::make('contracts')->label('Sees')->state(fn (Staff $record): string => $this->summary($record))->wrap(),
            ])
            ->emptyStateHeading('No staff')
            ->recordActions([$this->setAction()]);
    }

    private function summary(Staff $staff): string
    {
        if (StaffContracts::seesAll($staff)) {
            return 'All contracts';
        }

        $names = StaffContracts::query()->whereKey(StaffContracts::ids($staff) ?? [])->orderBy('name')->pluck('name')->all();

        return $names === [] ? 'No contracts' : implode(', ', $names);
    }

    private function setAction(): Action
    {
        return Action::make('setAccess')
            ->label('Set contracts')
            ->icon('heroicon-m-building-office-2')
            ->modalHeading(fn (Staff $record): string => 'Contracts for '.$record->full_name)
            ->modalDescription('A limited person sees only the contracts chosen here. Super admins always see every contract.')
            ->fillForm(fn (Staff $record): array => [
                'all' => ! (bool) $record->getAttribute('contracts_limited'),
                'contracts' => StaffContractAccess::query()->where('staff_id', $record->getKey())->pluck('contract_id')->map(fn (mixed $id): int => (int) $id)->all(),
            ])
            ->schema([
                Toggle::make('all')->label('All contracts')->live(),
                Select::make('contracts')->label('Contracts')->multiple()->searchable()
                    ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->hidden(fn ($get): bool => (bool) $get('all')),
            ])
            ->action(function (Staff $record, array $data): void {
                $by = Auth::guard(StaffRoles::GUARD)->user();

                Outcome::run(fn () => app(StaffContractGrants::class)->set(
                    $record,
                    ! (bool) ($data['all'] ?? false),
                    array_map('intval', (array) ($data['contracts'] ?? [])),
                    $by instanceof Staff ? $by : throw new AuthorizationException,
                ), 'Contract access changed');
            });
    }
}
