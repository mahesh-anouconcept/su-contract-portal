<?php

namespace App\Invoicing;

use App\ContractEngine\ClientIdentity;
use App\Lunar\Models\OrderLine;
use App\Models\ContractVersion;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Orders\BillableFrom;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The daily billing run for the current contract (Task 15). In one transaction, under the contract's
 * billing row lock, it brings the invoices in line with what is owed:
 *
 * - An order is billed once its delivery day plus the contract's cycle (14 or 30 days, from the
 *   version it was placed under) is today or earlier, in Australia/Sydney. An order with no cycle is not billed.
 * - Per order line it works out the units owed (Billables::targetUnits) and compares them with the
 *   units already handled: on a draft, on a sent invoice (net of credits) or written off.
 * - Missing units go on today's draft for the contract (one draft per contract per billing day,
 *   lines grouped by order). A draft holds its units, so a re-run bills nothing twice, and a crash
 *   changes nothing (the whole run is one transaction).
 * - Too many units (a return after invoicing) come off a draft first, then are credited by a
 *   credit note against the sent invoice that billed them. Credit notes are numbered and get a PDF at once.
 *
 * The GST of each piece is the difference of the cumulative split (Apportion), taken against the
 * units on sent invoices only, so what is billed never drifts from the order line's GST.
 */
final class InvoiceGenerator
{
    public function __construct(
        private readonly Billables $billables,
        private readonly InvoiceLocks $locks,
        private readonly InvoiceNumbers $numbers,
        private readonly InvoicePdf $pdf,
        private readonly ContractContext $context,
    ) {}

    /**
     * @return array{billed_units: int, credited_units: int, invoice_id: int|null, credit_note_ids: list<int>}
     */
    public function run(?CarbonImmutable $now = null): array
    {
        $today = ($now ?? CarbonImmutable::now(BillableFrom::TIMEZONE))->setTimezone(BillableFrom::TIMEZONE)->startOfDay();

        return DB::transaction(function () use ($today): array {
            $this->locks->contract();
            $result = ['billed_units' => 0, 'credited_units' => 0, 'invoice_id' => null, 'credit_note_ids' => []];
            $adds = [];
            $credits = [];

            foreach ($this->billables->due($today) as $due) {
                $lines = OrderLine::query()->where('order_id', $due->order->order_id)->orderBy('id')->get();
                $ledger = $this->billables->ledger($lines->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

                foreach ($lines as $line) {
                    $have = $ledger[$line->id];
                    $need = $this->billables->targetUnits($line) - $have['draft'] - $have['sent'] - $have['written_off'];

                    if ($need > 0) {
                        $adds[] = ['due' => $due, 'line' => $line, 'units' => $need];
                    } elseif ($need < 0) {
                        $excess = min(-$need, $have['draft'] + $have['sent']);
                        $fromDraft = min($excess, $have['draft']);

                        if ($fromDraft > 0) {
                            $this->shrinkDrafts($line, $fromDraft);
                            $result['credited_units'] += $fromDraft;
                        }

                        if ($excess > $fromDraft) {
                            $credits[] = ['line' => $line, 'units' => $excess - $fromDraft];
                        }
                    }
                }
            }

            if ($adds !== []) {
                $draft = $this->addToDraft($adds, $today);
                $result['invoice_id'] = $draft->id;
                $result['billed_units'] = array_sum(array_column($adds, 'units'));
            }

            foreach ($credits as $credit) {
                $result['credited_units'] += $credit['units'];
            }

            $result['credit_note_ids'] = $this->issueReturnCredits($credits, $today);

            return $result;
        });
    }

    /**
     * Sets the GST (and the invoice totals) of a draft from the sent invoices' units: each draft line
     * takes the cumulative GST between the units already on sent invoices and those plus its own.
     * Called when a draft changes and again at Send.
     */
    public function recalculate(Invoice $draft): Invoice
    {
        $bases = [];
        $gst = 0;
        $total = 0;

        foreach ($draft->lines()->orderBy('id')->get() as $line) {
            $order = OrderLine::query()->findOrFail($line->order_line_id);
            $bases[$line->order_line_id] ??= $this->billables->ledger([(int) $line->order_line_id])[$line->order_line_id]['sent'];
            $before = $bases[$line->order_line_id];
            $after = $before + $line->units;
            $share = Apportion::gstBetween($order->tax_total, $order->quantity, $before, $after);
            $bases[$line->order_line_id] = $after;

            if ($line->gst_cents !== $share) {
                $line->forceFill(['gst_cents' => $share])->save();
            }

            $gst += $share;
            $total += $line->total_cents;
        }

        $draft->forceFill(['gst_cents' => $gst, 'total_cents' => $total])->save();

        return $draft;
    }

    /**
     * @param  list<array{due: DueOrder, line: OrderLine, units: int}>  $adds
     */
    private function addToDraft(array $adds, CarbonImmutable $today): Invoice
    {
        $newest = collect($adds)->map(fn (array $add): ContractVersion => $add['due']->version)->sortByDesc('number')->first();
        $terms = Billables::termsIn($newest->snapshot);
        $contract = $this->context->contract();
        $draft = Invoice::query()->where('kind', Invoice::KIND_INVOICE)->where('status', Invoice::DRAFT)->whereDate('billing_day', $today->toDateString())->lockForWrite()->first();

        if ($draft === null) {
            $draft = new Invoice;
            $draft->forceFill([
                'kind' => Invoice::KIND_INVOICE, 'status' => Invoice::DRAFT, 'billing_day' => $today->toDateString(),
            ]);
        }

        $draft->forceFill([
            'contract_version_id' => max((int) $draft->contract_version_id, $newest->id),
            'buyer_name' => app(ClientIdentity::class)->legalName($contract),
            'recipient_name' => $terms['name'],
            'recipient_email' => $terms['email'],
            'payment_terms_days' => $terms['days'],
        ])->save();
        $draft->refresh(); // a new row's database defaults are part of what the stale check compares

        foreach ($adds as $add) {
            $line = new InvoiceLine;
            $line->forceFill([
                'invoice_id' => $draft->id,
                'order_id' => $add['line']->order_id,
                'order_line_id' => $add['line']->id,
                'line_type' => $add['line']->line_type,
                'description' => mb_substr((string) $add['line']->description, 0, 255),
                'units' => $add['units'],
                'unit_price_cents' => $add['line']->unit_price,
                'total_cents' => $add['units'] * $add['line']->unit_price,
                'gst_cents' => 0,
            ])->save();
        }

        return $this->recalculate($draft);
    }

    /** Takes units off draft lines of an order line, newest first. A line left with no units is removed. */
    private function shrinkDrafts(OrderLine $line, int $units): void
    {
        $touched = [];

        $draftLines = InvoiceLine::query()->where('order_line_id', $line->id)->whereNull('credits_line_id')
            ->whereHas('invoice', fn ($invoice) => $invoice->where('kind', Invoice::KIND_INVOICE)->where('status', Invoice::DRAFT))
            ->orderByDesc('id')->get();

        foreach ($draftLines as $draftLine) {
            if ($units < 1) {
                break;
            }

            $take = min($units, $draftLine->units);
            $units -= $take;
            $touched[$draftLine->invoice_id] = true;

            if ($take === $draftLine->units) {
                $draftLine->delete();
            } else {
                $draftLine->forceFill(['units' => $draftLine->units - $take, 'total_cents' => ($draftLine->units - $take) * $draftLine->unit_price_cents])->save();
            }
        }

        foreach (array_keys($touched) as $invoiceId) {
            $draft = Invoice::query()->whereKey($invoiceId)->lockForWrite()->firstOrFail();

            if ($draft->lines()->doesntExist()) {
                $draft->forceFill(['status' => Invoice::DISCARDED, 'total_cents' => 0, 'gst_cents' => 0])->save();
            } else {
                $this->recalculate($draft);
            }
        }
    }

    /**
     * One credit note per sent invoice that billed units now returned.
     *
     * @param  list<array{line: OrderLine, units: int}>  $credits
     * @return list<int> the credit note ids
     */
    private function issueReturnCredits(array $credits, CarbonImmutable $today): array
    {
        $notes = [];

        foreach ($credits as $credit) {
            $left = $credit['units'];

            foreach ($this->billables->creditable($credit['line']->id) as $room) {
                if ($left < 1) {
                    break;
                }

                $take = min($left, $room['remaining']);
                $left -= $take;
                $notes[$room['line']->invoice_id][] = ['original' => $room['line'], 'order_line' => $credit['line'], 'units' => $take];
            }
        }

        $ids = [];
        ksort($notes);

        // Every original is locked, in ascending id, before the first note takes a number (lock order: contract, invoices, counter).
        $originals = Invoice::query()->whereIn('id', array_keys($notes))->orderBy('id')->lockForWrite()->get()->keyBy('id');

        foreach ($notes as $invoiceId => $pieces) {
            $ids[] = $this->issueCreditNote($originals->get($invoiceId) ?? throw (new ModelNotFoundException)->setModel(Invoice::class, [$invoiceId]), $pieces, Invoice::CREDIT_RETURN, $today)->id;
        }

        return $ids;
    }

    /**
     * Writes and issues one credit note against a sent invoice: its lines, the GST taken back from
     * the cumulative split, its number and its PDF. The caller holds the contract lock and the original's row lock.
     *
     * @param  list<array{original: InvoiceLine, order_line: OrderLine, units: int}>  $pieces
     * @param  'void'|'return'  $reason
     */
    public function issueCreditNote(Invoice $original, array $pieces, string $reason, CarbonImmutable $today): Invoice
    {
        $note = new Invoice;
        $note->forceFill([
            'kind' => Invoice::KIND_CREDIT_NOTE, 'status' => Invoice::DRAFT, 'credit_reason' => $reason,
            'credits_invoice_id' => $original->id, 'billing_day' => $today->toDateString(),
            'contract_version_id' => $original->contract_version_id, 'buyer_name' => $original->buyer_name,
            'recipient_name' => $original->recipient_name, 'recipient_email' => $original->recipient_email,
            'payment_terms_days' => $original->payment_terms_days,
        ])->save();
        $note->refresh();

        $gst = 0;
        $total = 0;
        $sentUnits = [];

        foreach ($pieces as $piece) {
            $orderLine = $piece['order_line'];
            $sentUnits[$orderLine->id] ??= $this->billables->ledger([$orderLine->id])[$orderLine->id]['sent'];
            $before = $sentUnits[$orderLine->id];
            $after = $before - $piece['units'];
            $sentUnits[$orderLine->id] = $after;
            $share = $this->gstToCredit($piece['original'], $piece['units'], $orderLine, $before, $after);

            $line = new InvoiceLine;
            $line->forceFill([
                'invoice_id' => $note->id, 'order_id' => $orderLine->order_id, 'order_line_id' => $orderLine->id,
                'credits_line_id' => $piece['original']->id, 'line_type' => $piece['original']->line_type,
                'description' => $piece['original']->description, 'units' => $piece['units'],
                'unit_price_cents' => $piece['original']->unit_price_cents, 'total_cents' => $piece['units'] * $piece['original']->unit_price_cents,
                'gst_cents' => $share,
            ])->save();

            $gst += $share;
            $total += $piece['units'] * $piece['original']->unit_price_cents;
        }

        $note->forceFill([
            'status' => Invoice::ISSUED,
            'issued_on' => $today->toDateString(), 'total_cents' => $total, 'gst_cents' => $gst,
            'seller' => $original->seller, 'sent_at' => now(),
        ]);
        $taken = $this->numbers->takeWithPdf(InvoiceNumbers::CREDIT_NOTE, function (string $number) use ($note, $original): string {
            $note->forceFill(['number' => $number]);

            return $this->pdf->render($note, (string) $original->number);
        });
        $note->forceFill(['number' => $taken['number']]);
        $stored = $this->pdf->store($note, $taken['bytes']);
        $note->forceFill(['pdf_path' => $stored['path'], 'pdf_sha256' => $stored['sha256']])->save();

        return $note;
    }

    /**
     * The GST a credit takes back. A credit that takes back all the units still standing on an invoice
     * line takes back what is left of that line's own GST (its GST less earlier credits), so a full void
     * leaves no GST net. A part return uses the cumulative split.
     */
    private function gstToCredit(InvoiceLine $original, int $units, OrderLine $orderLine, int $before, int $after): int
    {
        $earlier = InvoiceLine::query()->where('credits_line_id', $original->id)
            ->whereHas('invoice', fn ($credit) => $credit->where('status', Invoice::ISSUED));

        if ($units === $original->units - (int) (clone $earlier)->sum('units')) {
            return $original->gst_cents - (int) $earlier->sum('gst_cents');
        }

        return -Apportion::gstBetween($orderLine->tax_total, $orderLine->quantity, $before, $after);
    }
}
