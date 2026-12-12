<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Enums\OrderState;
use App\Filament\Concerns\RequestsReturns;
use App\Filament\OrderScreens;
use App\Filament\Outcome;
use App\Lunar\Models\OrderLine;
use App\Models\Membership;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\OrderReturnLine;
use App\Models\Shipment;
use App\Orders\OrderSummary;
use App\Orders\OrderViews;
use App\Orders\Reorder;
use App\Returns\ReturnRequests;
use App\Shipping\OrderShipping;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Override;

/**
 * "My orders": the orders the signed-in person placed or that are for them, and nobody else's.
 * Every action runs on a record fetched through OrderViews::mine(), so a crafted request for
 * another order is refused. Tracking and cancelled units come from task 16A; cancelling an order is on the orders desk.
 */
class MyOrders extends Page implements HasTable
{
    use InteractsWithTable;
    use RequestsReturns;

    protected static ?string $slug = 'orders';

    protected static ?string $title = 'My orders';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-archive-box';

    protected static ?int $navigationSort = 3;

    public static function canAccess(): bool
    {
        return (bool) app(ClientAccess::class)->current()?->isActive();
    }

    /** The page draws its own heading (Figma 33:582). */
    #[Override]
    public function getHeading(): string|Htmlable
    {
        return '';
    }

    /** Which pill is on: all, open, delivered or returns. */
    #[Url(as: 'show', except: 'all')]
    public string $tab = 'all';

    /** @var array{refunded: array<int, int>, tracking: array<int, string>, waiting: array<int, string>}|null */
    protected ?array $subFacts = null;

    protected ?Membership $member = null;

    public function showOnly(string $tab): void
    {
        $this->tab = in_array($tab, ['all', 'open', 'delivered', 'returns'], true) ? $tab : 'all';
        $this->resetTable();
    }

    /**
     * The pills' own counts, from the same query the table uses (only this person's orders).
     *
     * @return array{all: int, open: int, delivered: int, returns: int}
     */
    private function counts(): array
    {
        $mine = fn (): Builder => app(OrderViews::class)->mine(app(ClientAccess::class)->current());

        return [
            'all' => $mine()->count(),
            'open' => $this->tabbed($mine(), 'open')->count(),
            'delivered' => $this->tabbed($mine(), 'delivered')->count(),
            'returns' => $this->tabbed($mine(), 'returns')->count(),
        ];
    }

    /** @param  Builder<OrderDetail>  $query
     * @return Builder<OrderDetail> */
    private function tabbed(Builder $query, string $tab): Builder
    {
        return match ($tab) {
            'open' => $query->whereNotIn('state', [OrderState::Delivered->value, OrderState::Rejected->value, OrderState::Cancelled->value, OrderState::ApprovalExpired->value, OrderState::PaymentExpired->value]),
            'delivered' => $query->where('state', OrderState::Delivered->value),
            'returns' => $query->whereIn('order_id', OrderReturn::query()->select('order_id')),
            default => $query,
        };
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.shop.orders-head')->viewData(['counts' => $this->counts(), 'tab' => $this->tab, 'shopUrl' => Shop::getUrl()]),
            EmbeddedTable::make(),
            View::make('filament.shop.orders-foot'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => $this->tabbed(app(OrderViews::class)->mine(app(ClientAccess::class)->current()), $this->tab)->with(['buyer.user', 'wearer.user', 'lines'])->withSum('lines as items', 'quantity'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('order_id')->label('Order')->formatStateUsing(fn (int $state): string => '#'.$state)
                    ->description(fn (OrderDetail $record): ?string => $this->sub($record)),
                TextColumn::make('created_at')->label('Placed')->dateTime('d/m/Y', 'Australia/Sydney'),
                TextColumn::make('items')->label('Items')->state(fn (OrderDetail $record): string => $record->lines->where('type', 'physical')->groupBy(fn ($line): string => (string) preg_replace('/ \(.*\)$/', '', (string) $line->description))->map(fn ($group, $name): string => ($group->sum('quantity') > 1 ? $group->sum('quantity').' × ' : '').$name)->implode(', '))->limit(48),
                TextColumn::make('total')->label('Total')->state(fn (OrderDetail $record): string => OrderSummary::dollars($record->employer_total_cents + $record->card_total_cents))->alignEnd(),
                TextColumn::make('card_total_cents')->label('You paid')->formatStateUsing(fn (int $state): string => OrderSummary::dollars($state))->alignEnd(),
                ViewColumn::make('state')->label('Status')->view('filament.shop.order-status'),
                ViewColumn::make('open')->label('')->view('filament.shop.order-chevron'),
            ])
            ->paginated([25])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading('No orders yet')
            ->recordUrl(fn (OrderDetail $record): string => OrderConfirmationPage::getUrl(['orderId' => $record->order_id]))
            ->recordActions([
                ActionGroup::make([
                    OrderScreens::viewAction(),
                    Action::make('open')->label('Open')->icon('heroicon-m-arrow-top-right-on-square')->color('gray')
                        ->url(fn (OrderDetail $record): string => OrderConfirmationPage::getUrl(['orderId' => $record->order_id])),
                    $this->trackingAction(),
                    $this->clientReturnAction(),
                    $this->reorderAction(),
                ])->label('More'),
            ]);
    }

    /** The signed-in person, read once per request however many rows ask. */
    private function signedInMember(): ?Membership
    {
        return $this->member ??= app(ClientAccess::class)->current();
    }

    /**
     * The grey line under the order number (Figma 30:588): the refund, the tracking number, who an order
     * waits for, a bulk order, or who it was placed by or for. Each comes from the order's own records.
     */
    private function sub(OrderDetail $record): ?string
    {
        $this->subFacts ??= $this->loadSubFacts($this->getTableRecords()->pluck('order_id')->map(fn ($id): int => (int) $id)->all());
        $facts = $this->subFacts;
        $refunded = $facts['refunded'][$record->order_id] ?? 0;

        if ($refunded > 0) {
            return 'Refunded '.OrderSummary::dollars($refunded);
        }

        $tracking = in_array($record->state, [OrderState::PartiallyShipped, OrderState::Shipped, OrderState::Delivered], true)
            ? ($facts['tracking'][$record->order_id] ?? null)
            : null;

        if (is_string($tracking) && $tracking !== '') {
            return 'Tracking '.$tracking;
        }

        if ($record->state === OrderState::AwaitingApproval) {
            return 'Waiting for '.(($facts['waiting'][$record->order_id] ?? null) === OrderApproval::SU ? 'Southern Uniforms' : 'your admin');
        }

        $me = $this->signedInMember();

        if ($record->order_batch_id !== null) {
            return 'Bulk order by '.$record->buyer?->user?->name;
        }

        if ($me === null || $record->buyer_membership_id === $record->wearer_membership_id) {
            return null;
        }

        return $record->buyer_membership_id === $me->getKey() ? 'For '.$record->wearer?->user?->name : 'Placed by '.$record->buyer?->user?->name;
    }

    /**
     * Refunds, latest tracking number and the waiting approval kind for one page of orders, in three
     * queries however many rows there are (all contract-scoped models).
     *
     * @param  list<int>  $orderIds
     * @return array{refunded: array<int, int>, tracking: array<int, string>, waiting: array<int, string>}
     */
    private function loadSubFacts(array $orderIds): array
    {
        $refunded = [];
        $tracking = [];
        $waiting = [];

        foreach (OrderReturnLine::query()->whereIn('order_id', $orderIds)->get(['order_id', 'refunded_cents']) as $row) {
            $refunded[(int) $row->order_id] = ($refunded[(int) $row->order_id] ?? 0) + (int) $row->refunded_cents;
        }

        foreach (Shipment::query()->whereIn('order_id', $orderIds)->where('status', 'applied')->whereNull('voided_at')->whereNotNull('tracking_number')->orderBy('id')->get(['order_id', 'tracking_number']) as $shipment) {
            $tracking[(int) $shipment->order_id] = (string) $shipment->tracking_number;
        }

        foreach (OrderApproval::query()->whereIn('order_id', $orderIds)->where('decision', OrderApproval::PENDING)->orderByDesc('round')->orderByDesc('step')->get(['order_id', 'kind']) as $approval) {
            $waiting[(int) $approval->order_id] = (string) $approval->kind;
        }

        return ['refunded' => $refunded, 'tracking' => $tracking, 'waiting' => $waiting];
    }

    /** Shipments with their tracking numbers and links, and any cancelled units, of one of my orders. */
    private function trackingAction(): Action
    {
        return Action::make('tracking')
            ->label('Tracking')
            ->icon('heroicon-m-truck')
            ->color('gray')
            ->visible(fn (OrderDetail $record): bool => in_array($record->state, [OrderState::PartiallyShipped, OrderState::Shipped, OrderState::Delivered], true))
            ->modalHeading(fn (OrderDetail $record): string => "Order #{$record->order_id}: shipping")
            ->modalContent(fn (OrderDetail $record) => view('filament.orders.shipping', ['shipping' => app(OrderShipping::class)->for($record->order_id)]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    private function clientReturnAction(): Action
    {
        return $this->returnAction(
            fn (OrderDetail $record): int => $record->order_id,
            fn (): Membership => app(ClientAccess::class)->current() ?? throw new AuthorizationException,
            fn (OrderDetail $record): bool => $record->lines->contains(fn (OrderLine $line): bool => $line->line_type === 'product' && $line->shipped > $line->returned)
                && ($me = $this->signedInMember()) !== null && app(ReturnRequests::class)->mayRequest($me, $record),
            false,
        );
    }

    private function reorderAction(): Action
    {
        return Action::make('reorder')
            ->label('Reorder')
            ->icon('heroicon-m-arrow-path')
            ->requiresConfirmation()
            ->modalDescription('The items go into your cart at today’s prices. Nothing is ordered until you check out.')
            ->action(function (OrderDetail $record): void {
                $me = app(ClientAccess::class)->current() ?? throw new AuthorizationException;
                $result = ['added' => 0, 'skipped' => []];

                if (! Outcome::run(function () use ($me, $record, &$result): void {
                    $result = app(Reorder::class)->toCart($me, $record->order_id);
                }, 'Items added to your cart')) {
                    return;
                }

                if ($result['skipped'] !== []) {
                    Notification::make()->warning()->title('Some items are no longer available')->body('Not added: '.implode(', ', $result['skipped']))->persistent()->send();
                }
            });
    }
}
