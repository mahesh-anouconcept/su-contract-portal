<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Auth\StaffContracts;
use App\Models\OrderReturn;
use App\Returns\StaffReturnReader;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Override;
use UnitEnum;

/**
 * Every return in the contracts the signed-in staff member may see, in every status. The list is read
 * only through StaffReturnReader, so a limited person never gets another contract's return, by list,
 * filter or record id.
 */
class ReturnsDesk extends Page implements HasTable
{
    use ChecksDeskAccess;
    use InteractsWithTable;

    public const PERMISSION = 'ViewAny:OrderReturn';

    protected static ?string $slug = 'returns-desk';

    protected static ?string $title = 'Returns';

    protected static ?string $navigationLabel = 'Returns';

    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-uturn-left';

    protected static ?int $navigationSort = 3;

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
            ->query(fn (): Builder => app(StaffReturnReader::class)->returns())
            ->defaultSort('order_returns.id', 'desc')
            ->paginated([20])
            ->defaultPaginationPageOption(20)
            ->columns([
                TextColumn::make('contract.name')->label('Contract'),
                TextColumn::make('rma')->label('Return')->sortable(),
                TextColumn::make('order_id')->label('Order')->prefix('#'),
                TextColumn::make('kind')->label('Why')->state(fn (OrderReturn $record): string => $record->kindLabel()),
                TextColumn::make('status')->label('Status')->badge()->color(fn (string $state, OrderReturn $record): string => $record->statusColor())->state(fn (OrderReturn $record): string => $record->statusLabel()),
                TextColumn::make('created_at')->label('Requested')->dateTime('j M Y g:ia', 'Australia/Sydney'),
            ])
            ->filters([
                SelectFilter::make('contract')->label('Contract')
                    ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => is_numeric($data['value'] ?? null) ? $query->where('order_returns.contract_id', (int) $data['value']) : $query),
                SelectFilter::make('status')->label('Status')
                    ->options(['requested' => 'Requested', 'approved' => 'Approved', 'received' => 'Received', 'completed' => 'Completed', 'rejected' => 'Rejected'])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('order_returns.status', (string) $data['value']) : $query),
            ])
            ->recordUrl(fn (OrderReturn $record): string => ReturnRecord::getUrl(['return' => $record->id]))
            ->emptyStateHeading('No returns to show')
            ->emptyStateDescription('Returns in the contracts you may see appear here.');
    }
}
