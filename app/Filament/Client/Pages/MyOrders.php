<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Enums\OrderState;
use App\Filament\Concerns\RequestsReturns;
use App\Filament\OrderScreens;
use App\Filament\Outcome;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\OrderSummary;
use App\Orders\OrderViews;
use App\Orders\Reorder;
use App\Returns\ReturnRequests;
use App\Shipping\OrderShipping;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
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

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(OrderViews::class)->mine(app(ClientAccess::class)->current())->with(['buyer.user', 'wearer.user'])->withSum('lines as items', 'quantity'))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('order_id')->label('Order')->prefix('#')->sortable(),
                TextColumn::make('created_at')->label('Date')->dateTime('j M Y', 'Australia/Sydney')->sortable(),
                TextColumn::make('state')->label('Status')->badge()->color(fn (OrderState $state): string => $state->color())->formatStateUsing(fn (OrderState $state): string => $state->label()),
                TextColumn::make('wearer.user.name')->label('For'),
                TextColumn::make('items')->label('Items')->numeric(),
                TextColumn::make('card_total_cents')->label('I pay by card')->formatStateUsing(fn (int $state): string => OrderSummary::dollars($state)),
                TextColumn::make('employer_total_cents')->label('Employer pays')->formatStateUsing(fn (int $state): string => OrderSummary::dollars($state)),
            ])
            ->filters([
                SelectFilter::make('state')->label('Status')->options(collect(OrderState::cases())->mapWithKeys(fn (OrderState $state): array => [$state->value => $state->label()])->all()),
            ])
            ->emptyStateHeading('No orders yet')
            ->recordActions([
                OrderScreens::viewAction(),
                Action::make('open')->label('Open')->icon('heroicon-m-arrow-top-right-on-square')->color('gray')
                    ->url(fn (OrderDetail $record): string => OrderConfirmationPage::getUrl(['orderId' => $record->order_id])),
                $this->trackingAction(),
                $this->clientReturnAction(),
                $this->reorderAction(),
            ]);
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
            fn (OrderDetail $record): bool => ($me = app(ClientAccess::class)->current()) !== null && app(ReturnRequests::class)->mayRequest($me, $record),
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
