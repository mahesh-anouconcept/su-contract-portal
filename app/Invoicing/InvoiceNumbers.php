<?php

namespace App\Invoicing;

use App\Models\InvoiceCounter;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The gap-free numbers. One series for invoices and one for credit notes, across every contract.
 * A number is taken only when an invoice is sent or a credit note is issued, by locking the series'
 * counter row inside the caller's transaction. If the transaction rolls back, the number goes back
 * with it, so no number is ever skipped. A draft has no number. Two requests at the same moment
 * wait for each other at the row lock and receive different numbers.
 */
final class InvoiceNumbers
{
    public const INVOICE = 'invoice';

    public const CREDIT_NOTE = 'credit_note';

    private const PREFIX = [self::INVOICE => 'INV-', self::CREDIT_NOTE => 'ADJ-'];

    /** Takes the next number in the series. Call it as the last step before the commit, in the caller's transaction. */
    public function next(string $series): string
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Take a number in the same transaction that uses it.');
        }

        $counter = InvoiceCounter::query()->where('series', $series)->lockForUpdate()->firstOrFail();
        $counter->forceFill(['last_number' => $counter->last_number + 1])->save();

        return self::PREFIX[$series].str_pad((string) $counter->last_number, 6, '0', STR_PAD_LEFT);
    }
}
