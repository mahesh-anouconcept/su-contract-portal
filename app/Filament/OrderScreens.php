<?php

namespace App\Filament;

use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\OrderApprovals;
use App\Orders\OrderSummary;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Auth\Access\AuthorizationException;
use Lunar\Admin\Models\Staff;

/**
 * The parts the two approvals inboxes (client panel and staff panel) share: the columns, the
 * "View" detail, and the Approve and Reject actions. The services check the person again.
 */
final class OrderScreens
{
    /** @return list<TextColumn> */
    public static function columns(): array
    {
        return [
            TextColumn::make('order_id')->label('Order')->prefix('#')->sortable(),
            TextColumn::make('buyer.user.name')->label('Placed by'),
            TextColumn::make('wearer.user.name')->label('For'),
            TextColumn::make('employer_total_cents')->label('Employer pays')->formatStateUsing(fn (int $state): string => OrderSummary::dollars($state)),
            TextColumn::make('card_total_cents')->label('Paid by card')->formatStateUsing(fn (int $state): string => OrderSummary::dollars($state)),
            TextColumn::make('expires')->label('Approve by')
                ->state(fn (OrderDetail $record): ?string => $record->approvals()->where('decision', 'pending')->min('expires_at'))
                ->dateTime('j M Y g:ia', 'Australia/Sydney'),
        ];
    }

    public static function viewAction(): Action
    {
        return Action::make('view')
            ->label('View')
            ->icon('heroicon-m-eye')
            ->color('gray')
            ->modalHeading(fn (OrderDetail $record): string => "Order #{$record->order_id}")
            ->modalContent(fn (OrderDetail $record) => view('filament.orders.summary', ['summary' => app(OrderSummary::class)->for($record->order_id)]))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /** @param  callable(): (Staff|Membership|null)  $actor  the signed-in person, passed on to the service */
    public static function approveAction(callable $actor): Action
    {
        return Action::make('approve')
            ->label('Approve')
            ->icon('heroicon-m-check')
            ->color('success')
            ->modalHeading(fn (OrderDetail $record): string => "Approve order #{$record->order_id}?")
            ->schema([Textarea::make('note')->label('Note (optional)')->maxLength(500)])
            ->action(fn (OrderDetail $record, array $data) => Outcome::run(
                fn () => app(OrderApprovals::class)->approve($record->order_id, $actor() ?? throw new AuthorizationException, $data['note'] ?? null),
                'Order approved',
            ));
    }

    /** @param  callable(): (Staff|Membership|null)  $actor  the signed-in person, passed on to the service */
    public static function rejectAction(callable $actor): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->icon('heroicon-m-x-mark')
            ->color('danger')
            ->modalHeading(fn (OrderDetail $record): string => "Reject order #{$record->order_id}?")
            ->modalDescription('The allowance is given back and anything paid by card is refunded in full.')
            ->schema([Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500)])
            ->action(fn (OrderDetail $record, array $data) => Outcome::run(
                fn () => app(OrderApprovals::class)->reject($record->order_id, $actor() ?? throw new AuthorizationException, (string) $data['reason']),
                'Order rejected',
            ));
    }
}
