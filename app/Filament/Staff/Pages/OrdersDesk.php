<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Auth\StaffContracts;
use App\Enums\OrderState;
use App\Filament\Outcome;
use App\Filament\Staff\StaffOrderActions;
use App\Models\OrderDetail;
use App\Orders\BillableFrom;
use App\Orders\OrderApprovals;
use App\Orders\OrdersExport;
use App\Orders\OrderSummary;
use App\Orders\StaffOrderReader;
use App\Reports\StaffInboxReader;
use BackedEnum;
use Filament\Actions\Action;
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
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Every order in the contracts the signed-in staff member may see, in every state. The list is read
 * only through StaffOrderReader, so a limited person never gets another contract's order, by list,
 * search, filter or record id. Delivery dates are the time the portal recorded delivery, not the
 * carrier's. The billable-from date is for the employer-paid part only.
 */
class OrdersDesk extends Page implements HasTable
{
    use ChecksDeskAccess;
    use HasInboxTabs;
    use InteractsWithTable;
    use StaffAllowanceActor;

    public const PERMISSION = 'ViewAny:OrderDetail';

    protected static ?string $slug = 'order-desk';

    protected static ?string $title = 'Orders desk';

    protected static ?string $navigationLabel = 'Orders';

    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-queue-list';

    protected static ?int $navigationSort = 1;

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
        return StaffInboxReader::ORDER_TABS;
    }

    protected function inboxTabCount(string $tab): ?int
    {
        return app(StaffInboxReader::class)->orders($tab, $this->chosenContract())->count();
    }

    /** @return array<string, array<string, string>> the status choices, grouped, from every OrderState case */
    public static function stateOptions(): array
    {
        $options = [];

        foreach (OrderState::cases() as $state) {
            $options[$state->group()][$state->value] = $state->label();
        }

        return $options;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(StaffInboxReader::class)->orders($this->currentTab()))
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->persistSortInSession()
            ->defaultSort('order_id', 'desc')
            ->paginated([20])
            ->defaultPaginationPageOption(20)
            ->searchPlaceholder('Order number, name or email')
            ->columns([
                TextColumn::make('contract.name')->label('Contract'),
                TextColumn::make('order_id')->label('Order')->prefix('#')->sortable()
                    ->searchable(query: fn (Builder $query, string $search): Builder => app(StaffOrderReader::class)->matching($query, $search)),
                TextColumn::make('wearer.user.name')->label('Person'),
                TextColumn::make('state')->label('Status')->badge()->color(fn (OrderState $state): string => $state->color())
                    ->formatStateUsing(fn (OrderState $state): string => $state->label()),
                TextColumn::make('employer_total_cents')->label('Employer pays')->state(fn (OrderDetail $record): string => OrderSummary::dollars(BillableFrom::of($record)->employerCents))
                    ->tooltip('Employer-paid items, less any units cancelled after part of the order shipped'),
                TextColumn::make('card_total_cents')->label('Card pays')->formatStateUsing(fn (int $state): string => OrderSummary::dollars($state)),
                TextColumn::make('delivered_at')->label('Delivered')->state(fn (OrderDetail $record): string => BillableFrom::of($record)->deliveredLabel())
                    ->placeholder('—')->tooltip('The time the portal recorded delivery, not the carrier’s'),
                TextColumn::make('billable_from')->label('Billable from')->state(fn (OrderDetail $record): string => BillableFrom::of($record)->label())
                    ->placeholder('—')->tooltip('Delivery date plus the contract’s billing cycle. Employer-paid items only.'),
            ])
            ->filters([
                SelectFilter::make('contract')->label('Contract')
                    ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->default(fn (): ?int => StaffContracts::findBySlug(request()->query('contract'))?->id)
                    ->query(fn (Builder $query, array $data): Builder => app(StaffOrderReader::class)->filtered($query, $data['value'] ?? null, null)),
                SelectFilter::make('state')->label('Status')->options(self::stateOptions())
                    ->query(fn (Builder $query, array $data): Builder => app(StaffOrderReader::class)->filtered($query, null, $data['value'] ?? null)),
            ])
            ->toolbarActions([
                StaffOrderActions::bulkApprove(fn () => self::actor())
                    ->visible(fn (): bool => StaffActor::allows(Filament::auth()->user(), OrderApprovals::APPROVE_PERMISSION)),
            ])
            ->recordUrl(fn (OrderDetail $record): string => OrderDeskRecord::getUrl(['order' => $record->order_id]))
            ->emptyStateHeading('No orders to show')
            ->emptyStateDescription('Orders in the contracts you may see appear here.');
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')
                ->label('Export CSV')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => StaffActor::allows(Filament::auth()->user(), OrdersExport::PERMISSION))
                ->tooltip('Downloads the orders you can see here, with the tab, filters and search you have set. Up to '.number_format(OrdersExport::CAP).' orders.')
                ->action(function (): ?StreamedResponse {
                    $response = null;

                    Outcome::run(function () use (&$response): void {
                        $response = app(OrdersExport::class)->download(
                            self::actor(),
                            $this->tableFilters['contract']['value'] ?? null,
                            $this->tableFilters['state']['value'] ?? null,
                            (string) $this->tableSearch,
                            $this->currentTab(),
                        );
                    }, 'Export ready');

                    return $response;
                }),
        ];
    }
}
