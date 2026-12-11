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

    public static function isOverdue(Invoice $invoice): bool
    {
        return ! $invoice->isCreditNote()
            && $invoice->status === Invoice::SENT
            && $invoice->due_on !== null
            && $invoice->due_on->toDateString() < self::today()->toDateString()
            && InvoicePayments::balance($invoice) > 0;
    }

    public static function label(Invoice $invoice): string
    {
        if ($invoice->isCreditNote()) {
            return 'Issued';
        }

        return match (true) {
            $invoice->status === Invoice::DRAFT => 'Draft',
            $invoice->status === Invoice::DISCARDED => 'Discarded',
            $invoice->status === Invoice::VOID => 'Void',
            InvoicePayments::balance($invoice) < 1 => 'Paid',
            self::isOverdue($invoice) => 'Overdue',
            default => 'Sent',
        };
    }

    /** The Filament badge colour that goes with label(). */
    public static function color(Invoice $invoice): string
    {
        return match (self::label($invoice)) {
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
