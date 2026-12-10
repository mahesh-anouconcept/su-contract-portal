<?php

namespace App\Invoicing;

use App\Allowances\StaffActor;
use App\Audit\AuditRow;
use App\Lunar\Models\OrderLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceWriteOff;
use App\Orders\BillableFrom;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * Staff void a sent invoice (Task 15). It is refused while any payment stands on it (reverse the
 * payments first). A void issues a credit note for everything not already credited, then marks the
 * invoice void. The voided units are billed again by the next run, unless staff tick "do not bill
 * again": then a write-off records them and the run leaves them alone.
 */
final class InvoiceVoids
{
    public const PERMISSION = 'Void:Invoice';

    public function __construct(
        private readonly InvoiceLocks $locks,
        private readonly InvoiceGenerator $generator,
    ) {}

    /** Returns the credit note that was issued. */
    public function void(int $invoiceId, string $reason, bool $doNotBillAgain, Staff $by): Invoice
    {
        $reason = trim($reason);

        return DB::transaction(function () use ($invoiceId, $reason, $doNotBillAgain, $by): Invoice {
            $staff = StaffActor::assert($by, self::PERMISSION);
            $this->locks->contract();
            $invoice = Invoice::query()->whereKey($invoiceId)->lockForUpdate()->firstOrFail();

            if ($invoice->isCreditNote() || $invoice->status !== Invoice::SENT) {
                throw new InvoiceRefused('Only a sent invoice can be voided.');
            }

            if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
                throw new InvoiceRefused('Say why the invoice is voided (3 to 500 characters).');
            }

            if (InvoicePayments::paid($invoice) > 0) {
                throw new InvoiceRefused('This invoice has payments recorded. Reverse them first, then void it.');
            }

            $pieces = $this->remaining($invoice);

            if ($pieces === []) {
                throw new InvoiceRefused('Everything on this invoice has already been credited.');
            }

            $today = CarbonImmutable::now(BillableFrom::TIMEZONE)->startOfDay();
            $note = $this->generator->issueCreditNote($invoice, $pieces, Invoice::CREDIT_VOID, $today);

            $invoice->forceFill(['status' => Invoice::VOID, 'voided_at' => now(), 'void_reason' => $reason, 'do_not_bill_again' => $doNotBillAgain])->save();

            if ($doNotBillAgain) {
                foreach ($pieces as $piece) {
                    $writeOff = new InvoiceWriteOff;
                    $writeOff->forceFill([
                        'invoice_id' => $invoice->id, 'order_id' => $piece['order_line']->order_id, 'order_line_id' => $piece['order_line']->id,
                        'units' => $piece['units'], 'cents' => $piece['units'] * $piece['original']->unit_price_cents, 'reason' => $reason,
                    ])->save();
                }
            }

            AuditRow::write($invoice, 'invoice_voided', $staff, ['status' => Invoice::SENT], [
                'staff_id' => $staff->getKey(), 'number' => $invoice->number, 'credit_note' => $note->number, 'reason' => $reason, 'do_not_bill_again' => $doNotBillAgain,
            ], $invoice->contract_id);

            return $note;
        });
    }

    /**
     * What this invoice billed that no credit note has taken back.
     *
     * @return list<array{original: InvoiceLine, order_line: OrderLine, units: int}>
     */
    private function remaining(Invoice $invoice): array
    {
        $lines = $invoice->lines()->orderBy('id')->get();
        $credited = InvoiceLine::query()->whereIn('credits_line_id', $lines->pluck('id'))
            ->whereHas('invoice', fn ($credit) => $credit->where('status', Invoice::ISSUED))->get()->groupBy('credits_line_id');
        $pieces = [];

        foreach ($lines as $line) {
            $units = $line->units - (int) ($credited[$line->id] ?? collect())->sum('units');

            if ($units > 0) {
                $pieces[] = ['original' => $line, 'order_line' => OrderLine::query()->findOrFail($line->order_line_id), 'units' => $units];
            }
        }

        return $pieces;
    }
}
