<?php

namespace App\Listeners;

use App\Models\Contract;
use App\Models\Invoice;
use App\Notifications\InvoiceSent;
use App\Support\ContractContext;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sets an invoice's email time when its email has really gone out (Task 15). The email has already
 * been sent, so a failed write is logged and never fails the job: a retry would send it twice.
 */
final class MarkInvoiceEmailed
{
    public function __construct(private readonly ContractContext $context) {}

    public function handle(NotificationSent $event): void
    {
        $notification = $event->notification;

        if (! $notification instanceof InvoiceSent || $event->channel !== 'mail' || $notification->invoiceId === null || $notification->contractId === null) {
            return;
        }

        try {
            $contract = Contract::query()->findOrFail($notification->contractId);
            $this->context->run($contract, fn (): bool => Invoice::query()->whereKey($notification->invoiceId)->firstOrFail()->forceFill(['emailed_at' => now()])->save());
        } catch (Throwable $exception) {
            Log::critical('An invoice email was sent but its email time could not be saved.', [
                'invoice_id' => $notification->invoiceId,
                'exception' => $exception::class,
            ]);
        }
    }
}
