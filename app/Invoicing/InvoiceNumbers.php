<?php

namespace App\Invoicing;

use App\Models\InvoiceCounter;
use Closure;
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

        return $this->format($series, $counter->last_number);
    }

    /**
     * Draws a document's PDF and takes its number, without holding the counter lock while the PDF is drawn.
     * It reads the number the counter will probably give (no lock), draws the PDF with it, then takes the
     * number under the lock. If another sender took that number first, it draws again under the lock (rare).
     *
     * @param  Closure(string): string  $render  draws the PDF for a number
     * @return array{number: string, bytes: string}
     */
    public function takeWithPdf(string $series, Closure $render): array
    {
        $expected = $this->format($series, (int) InvoiceCounter::query()->where('series', $series)->value('last_number') + 1);
        $bytes = $render($expected);
        $number = $this->next($series);

        return ['number' => $number, 'bytes' => $number === $expected ? $bytes : $render($number)];
    }

    private function format(string $series, int $number): string
    {
        return self::PREFIX[$series].str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }
}
