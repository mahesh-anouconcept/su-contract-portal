<?php

namespace App\Invoicing;

use App\Models\Invoice;
use App\Orders\BillableFrom;
use Carbon\CarbonImmutable;

/** The words a person sees for an invoice's state, and whether it is overdue. One place, so every screen says the same. */
final class InvoiceStatus
{
    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now(BillableFrom::TIMEZONE)->startOfDay();
    }

    /** @param  int|null  $balance  what is still owed, when the caller already worked it out (a list across contracts) */
    public static function isOverdue(Invoice $invoice, ?int $balance = null): bool
    {
        return ! $invoice->isCreditNote()
            && $invoice->status === Invoice::SENT
            && $invoice->due_on !== null
            && $invoice->due_on->toDateString() < self::today()->toDateString()
            && ($balance ?? InvoicePayments::balance($invoice)) > 0;
    }

    /** @param  int|null  $balance  what is still owed, when the caller already worked it out (a list across contracts) */
    public static function label(Invoice $invoice, ?int $balance = null): string
    {
        if ($invoice->isCreditNote()) {
            return 'Issued';
        }

        return match (true) {
            $invoice->status === Invoice::DRAFT => 'Draft',
            $invoice->status === Invoice::DISCARDED => 'Discarded',
            $invoice->status === Invoice::VOID => 'Void',
            ($balance ?? InvoicePayments::balance($invoice)) < 1 => 'Paid',
            self::isOverdue($invoice, $balance) => 'Overdue',
            default => 'Sent',
        };
    }

    /** The Filament badge colour that goes with label(). */
    public static function color(Invoice $invoice, ?int $balance = null): string
    {
        return match (self::label($invoice, $balance)) {
            'Paid', 'Issued' => 'success',
            'Overdue' => 'danger',
            'Sent' => 'info',
            default => 'gray', // draft, discarded, void
        };
    }

    public static function kindLabel(Invoice $invoice): string
    {
        return $invoice->isCreditNote() ? 'Adjustment note' : 'Invoice';
    }
}
