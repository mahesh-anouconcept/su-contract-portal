<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Auth\StaffContracts;
use App\Filament\Staff\Support\ContractArea;
use App\Models\OrderReturn;
use App\Reports\DashboardPeriod;
use App\Reports\StaffInboxReader;
use BackedEnum;
use Carbon\CarbonImmutable;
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
    use HasInboxTabs;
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
        return $schema->components([$this->inboxTabsView(), EmbeddedTable::make()]);
    }

    /** @return array<string, string> */
    protected function inboxTabs(): array
    {
        return StaffInboxReader::RETURN_TABS;
    }

    protected function inboxTabCount(string $tab): ?int
    {
        return app(StaffInboxReader::class)->returns($tab, $this->chosenContract())->count();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(StaffInboxReader::class)->returns($this->currentTab()))
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistSortInSession()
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
                TextColumn::make('target')->label('5-day target')->badge()
                    ->state(fn (OrderReturn $record): string => self::target($record))
                    ->color(fn (OrderReturn $record): string => self::targetColor($record)),
            ])
            ->filters([
                SelectFilter::make('contract')->label('Contract')
                    ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => is_numeric($data['value'] ?? null) ? $query->where('order_returns.contract_id', (int) $data['value']) : $query),
                SelectFilter::make('status')->label('Status')
                    ->options(['requested' => 'Requested', 'approved' => 'Approved', 'received' => 'Received', 'completed' => 'Completed', 'rejected' => 'Rejected'])
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('order_returns.status', (string) $data['value']) : $query),
            ])
            ->recordUrl(fn (OrderReturn $record): string => ReturnRecord::getUrl(['contract' => ContractArea::slugOf($record->contract_id), 'returnId' => $record->id]))
            ->emptyStateHeading('No returns to show')
            ->emptyStateDescription('Returns in the contracts you may see appear here.');
    }

    /** Whole Sydney days from the request to now (open) or to the finish (done). */
    private static function days(OrderReturn $record): int
    {
        $open = in_array($record->status, OrderReturn::OPEN, true);
        $end = $open ? CarbonImmutable::now(DashboardPeriod::TZ) : CarbonImmutable::parse($record->completed_at ?? $record->created_at)->setTimezone(DashboardPeriod::TZ);

        return (int) CarbonImmutable::parse($record->created_at)->setTimezone(DashboardPeriod::TZ)->startOfDay()->diffInDays($end->startOfDay());
    }

    /** Days since the return was asked for, against the target. A finished return shows how long it took. */
    private static function target(OrderReturn $record): string
    {
        $days = self::days($record);

        return in_array($record->status, OrderReturn::OPEN, true)
            ? 'Day '.$days.' of '.StaffInboxReader::RETURN_TARGET_DAYS
            : ($days <= StaffInboxReader::RETURN_TARGET_DAYS ? 'Done in '.$days.' days' : 'Done late ('.$days.' days)');
    }

    private static function targetColor(OrderReturn $record): string
    {
        $days = self::days($record);
        $open = in_array($record->status, OrderReturn::OPEN, true);

        return match (true) {
            $days > StaffInboxReader::RETURN_TARGET_DAYS => 'danger',
            $open && $days >= StaffInboxReader::RETURN_TARGET_DAYS - 1 => 'warning',
            default => $open ? 'gray' : 'success',
        };
    }
}
