<?php

namespace App\Filament\Staff;

use App\Filament\Outcome;
use App\Models\OrderDetail;
use App\Orders\OrderApprovals;
use App\Orders\OrderRefused;
use App\Orders\OrderSummary;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\HtmlString;
use Lunar\Admin\Models\Staff;

/**
 * Approve and reject for the staff inboxes, which list orders from many contracts at once. Each order
 * is decided inside its own contract (ContractContext), and OrderApprovals checks the person, the
 * order and the contract again under its lock, writing the audit rows itself. A bulk action goes one
 * order at a time: one that changed meanwhile, or that the person may not decide, is left as it is and
 * named in the result; it never stops the rest. The rows come from the staff reader, so a selection can
 * only ever hold orders in contracts the person may see.
 */
final class StaffOrderActions
{
    /** The order's detail in a window, read inside the order's own contract. */
    public static function view(): Action
    {
        return Action::make('view')
            ->label('View')
            ->icon('heroicon-m-eye')
            ->color('gray')
            ->modalHeading(fn (OrderDetail $record): string => "Order #{$record->order_id}")
            ->modalContent(fn (OrderDetail $record) => app(ContractContext::class)->run(
                $record->contract ?? throw new ModelNotFoundException,
                fn () => new HtmlString(view('filament.orders.summary', ['summary' => app(OrderSummary::class)->for($record->order_id)])->render()),
            ))
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    /** @param  callable(): Staff  $actor */
    public static function approve(callable $actor): Action
    {
        return Action::make('approve')
            ->label('Approve')
            ->icon('heroicon-m-check')
            ->color('success')
            ->modalHeading(fn (OrderDetail $record): string => "Approve order #{$record->order_id}?")
            ->schema([Textarea::make('note')->label('Note (optional)')->maxLength(500)])
            ->action(fn (OrderDetail $record, array $data) => Outcome::run(
                fn () => self::decide($record, $actor(), true, $data['note'] ?? null),
                'Order approved',
            ));
    }

    /** @param  callable(): Staff  $actor */
    public static function reject(callable $actor): Action
    {
        return Action::make('reject')
            ->label('Reject')
            ->icon('heroicon-m-x-mark')
            ->color('danger')
            ->modalHeading(fn (OrderDetail $record): string => "Reject order #{$record->order_id}?")
            ->modalDescription('The allowance is given back and anything paid by card is refunded in full.')
            ->schema([Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500)])
            ->action(fn (OrderDetail $record, array $data) => Outcome::run(
                fn () => self::decide($record, $actor(), false, (string) $data['reason']),
                'Order rejected',
            ));
    }

    /** @param  callable(): Staff  $actor */
    public static function bulkApprove(callable $actor): BulkAction
    {
        return BulkAction::make('approveSelected')
            ->label('Approve selected')
            ->icon('heroicon-m-check')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading('Approve the selected orders?')
            ->modalDescription('Each order is checked again as it is approved. Any that can no longer be approved are left as they are.')
            ->modalSubmitActionLabel('Approve them')
            ->deselectRecordsAfterCompletion()
            ->action(fn (Collection $records) => self::each($records, $actor(), true, null));
    }

    /** @param  callable(): Staff  $actor */
    public static function bulkReject(callable $actor): BulkAction
    {
        return BulkAction::make('rejectSelected')
            ->label('Reject selected')
            ->icon('heroicon-m-x-mark')
            ->color('danger')
            ->modalHeading('Reject the selected orders?')
            ->modalDescription('The allowance is given back and anything paid by card is refunded in full. The reason is kept on each order.')
            ->schema([Textarea::make('reason')->label('Why')->required()->minLength(3)->maxLength(500)])
            ->modalSubmitActionLabel('Reject them')
            ->deselectRecordsAfterCompletion()
            ->action(fn (Collection $records, array $data) => self::each($records, $actor(), false, (string) $data['reason']));
    }

    private static function decide(OrderDetail $order, Staff $by, bool $approve, ?string $text): void
    {
        $contract = $order->contract ?? throw new ModelNotFoundException;

        app(ContractContext::class)->run($contract, function () use ($order, $by, $approve, $text): void {
            $approve
                ? app(OrderApprovals::class)->approve($order->order_id, $by, $text)
                : app(OrderApprovals::class)->reject($order->order_id, $by, (string) $text);
        });
    }

    /** @param  Collection<int, Model>  $records */
    private static function each(Collection $records, Staff $by, bool $approve, ?string $text): void
    {
        $done = 0;
        $left = [];

        foreach ($records as $record) {
            if (! $record instanceof OrderDetail) {
                continue;
            }

            try {
                self::decide($record, $by, $approve, $text);
                $done++;
            } catch (OrderRefused|AuthorizationException|ModelNotFoundException) {
                $left[] = '#'.$record->order_id;
            }
        }

        $verb = $approve ? 'approved' : 'rejected';
        $note = Notification::make()->title($done === 1 ? "1 order {$verb}" : "{$done} orders {$verb}");

        if ($left === []) {
            $note->success()->send();

            return;
        }

        $note->warning()->body("Not {$verb}: ".implode(', ', $left).'. Open each one to see why.')->persistent()->send();
    }
}
