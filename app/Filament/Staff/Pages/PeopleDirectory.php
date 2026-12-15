<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Auth\StaffContracts;
use App\Filament\Staff\Support\ContractArea;
use App\Models\Membership;
use App\Orders\StaffOrderReader;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Override;
use UnitEnum;

/**
 * Everyone in the contracts the signed-in staff member may see (read only). People are read through
 * StaffOrderReader, so a limited person never gets another contract's people. There is no
 * last-sign-in column, because the portal does not record one.
 */
class PeopleDirectory extends Page implements HasTable
{
    use ChecksDeskAccess;
    use FiltersByContract;
    use InteractsWithTable;

    public const PERMISSION = 'ViewAny:Membership';

    protected static ?string $slug = 'people-directory';

    protected static ?string $title = 'People directory';

    protected static ?string $navigationLabel = 'People directory';

    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-identification';

    protected static ?int $navigationSort = 6;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), self::PERMISSION);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(StaffOrderReader::class)->memberships())
            ->defaultSort('id', 'desc')
            ->paginated([20])
            ->defaultPaginationPageOption(20)
            ->searchPlaceholder('Name or email')
            ->columns([
                TextColumn::make('user.name')->label('Name')
                    ->searchable(query: fn (Builder $query, string $search): Builder => app(StaffOrderReader::class)->matchingPeople($query, $search)),
                TextColumn::make('email')->label('Email')
                    ->state(fn (Membership $record): string => $record->is_recipient ? 'Does not sign in' : (string) $record->user->email),
                TextColumn::make('contract.name')->label('Contract'),
                TextColumn::make('account.name')->label('Branch'),
                TextColumn::make('role.name')->label('Role')->placeholder('Main admin'),
                TextColumn::make('status')->label('Status')->badge()
                    ->state(fn (Membership $record): string => match (true) {
                        $record->left_on !== null => 'Left '.$record->left_on->format('d/m/Y'),
                        $record->isActive() => 'Active',
                        default => 'Deactivated',
                    })
                    ->color(fn (string $state): string => $state === 'Active' ? 'success' : 'gray'),
            ])
            ->filters([
                SelectFilter::make('contract')->label('Contract')
                    ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => is_numeric($data['value'] ?? null) ? $query->where('contract_user.contract_id', (int) $data['value']) : $query),
                Filter::make('left')->label('Leavers only')
                    ->query(fn (Builder $query): Builder => $query->whereNotNull('contract_user.left_on')),
            ])
            ->recordUrl(fn (Membership $record): string => PersonRecord::getUrl(['contract' => ContractArea::slugOf($record->contract_id), 'personId' => $record->id]))
            ->emptyStateHeading('Nobody to show')
            ->emptyStateDescription('People in the contracts you may see appear here.');
    }
}
