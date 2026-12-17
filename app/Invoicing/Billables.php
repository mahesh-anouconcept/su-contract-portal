<?php

namespace App\Invoicing;

use App\ContractEngine\Blocks\InvoiceScheduleBlock;
use App\Enums\OrderState;
use App\Enums\Payer;
use App\Lunar\Models\OrderLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceWriteOff;
use App\Models\OrderDetail;
use App\Models\OrderStateChange;
use App\Orders\BillableFrom;
use App\Orders\CoveredUnits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * What can be billed, in the current contract. It never filters on BillableFrom::date() (which is
 * empty when the employer's total is nil): an allowance cover recorded after the order was delivered
 * creates employer units later, and those must still be billed.
 *
 * Units to bill per order line:
 * - employer product lines: shipped minus returned;
 * - card-paid product lines: the part covered from the allowance (employer_units), but never more than shipped minus returned;
 * - employer decoration lines: the quantity less the units credited by a faulty return (the decoration of
 *   a change-of-mind return is never credited);
 * - employer freight and adjustment lines: in full (the whole quantity);
 * - everything else (card-paid freight and so on): nothing. Card-paid amounts never go to the employer.
 *
 * Units already handled per order line: those on draft or sent invoices (less credited units), plus
 * those written off. Only what is left is billed.
 */
final class Billables
{
    /**
     * Delivered orders, each with its delivery day, cycle and version.
     *
     * @return Collection<int, DueOrder>
     */
    public function delivered(): Collection
    {
        $orders = OrderDetail::query()->where('state', OrderState::Delivered)->with('version')->orderBy('order_id')->get();
        $changes = OrderStateChange::query()->whereIn('order_id', $orders->pluck('order_id'))->where('to_state', OrderState::Delivered->value)
            ->orderBy('created_at')->orderBy('id')->get()->unique('order_id')->keyBy('order_id');

        return $orders->filter(fn (OrderDetail $order): bool => $changes->has($order->order_id))->map(fn (OrderDetail $order): DueOrder => new DueOrder(
            $order,
            $order->version,
            CarbonImmutable::parse($changes[$order->order_id]->created_at, config('app.timezone'))->setTimezone(BillableFrom::TIMEZONE)->startOfDay(),
            BillableFrom::cycleIn($order->version->snapshot),
        ))->values();
    }

    /**
     * Delivered orders whose billing cycle has ended on or before $today.
     *
     * @return Collection<int, DueOrder>
     */
    public function due(CarbonImmutable $today): Collection
    {
        return $this->delivered()->filter(fn (DueOrder $due): bool => $due->isDueOn($today))->values();
    }

    /**
     * Delivered orders whose contract version sets no billing cycle: they are never billed until staff fix the contract.
     *
     * @return Collection<int, DueOrder>
     */
    public function withoutCycle(): Collection
    {
        return $this->delivered()->filter(fn (DueOrder $due): bool => $due->cycleDays === null)->values();
    }

    /**
     * Is any delivered order still owed an invoice line? True when some line has units the employer owes
     * that no draft or sent invoice covers and no write-off clears, whatever the billing cycle says.
     * Task G2 reads it before a contract is archived, so billing is never stranded.
     */
    public function hasUnbilled(): bool
    {
        foreach ($this->delivered() as $due) {
            $lines = OrderLine::query()->where('order_id', $due->order->order_id)->orderBy('id')->get();
            $ledger = $this->ledger($lines->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

            foreach ($lines as $line) {
                $have = $ledger[$line->id];

                if ($this->targetUnits($line) - $have['draft'] - $have['sent'] - $have['written_off'] > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The units of this order line the employer owes for in total, now. */
    public function targetUnits(OrderLine $line): int
    {
        if ($line->line_type === 'product') {
            return match ($line->payer) {
                Payer::Employer->value => max(0, $line->shipped - $line->returned),
                default => $line->employer_units > 0 ? CoveredUnits::billable($line, CoveredUnits::givenBack($line->id)) : 0,
            };
        }

        if ($line->payer !== Payer::Employer->value) {
            return 0;
        }

        return $line->line_type === 'decoration' ? max(0, $line->quantity - $line->returned) : $line->quantity;
    }

    /**
     * Units already handled, per order line id: in drafts, on sent invoices net of credits, and written off.
     *
     * @param  list<int>  $orderLineIds
     * @return array<int, array{draft: int, sent: int, written_off: int}>
     */
    public function ledger(array $orderLineIds): array
    {
        $ledger = array_fill_keys($orderLineIds, ['draft' => 0, 'sent' => 0, 'written_off' => 0]);

        if ($orderLineIds === []) {
            return $ledger;
        }

        $invoiced = InvoiceLine::query()->whereIn('order_line_id', $orderLineIds)->whereNull('credits_line_id')
            ->whereHas('invoice', fn ($invoice) => $invoice->where('kind', Invoice::KIND_INVOICE)->whereIn('status', [Invoice::DRAFT, Invoice::SENT]))
            ->with('invoice')->get();
        $sentIds = [];

        foreach ($invoiced as $line) {
            $key = $line->invoice->status === Invoice::DRAFT ? 'draft' : 'sent';
            $ledger[$line->order_line_id][$key] += $line->units;

            if ($key === 'sent') {
                $sentIds[] = $line->id;
            }
        }

        $credits = InvoiceLine::query()->whereIn('credits_line_id', $sentIds)
            ->whereHas('invoice', fn ($invoice) => $invoice->where('kind', Invoice::KIND_CREDIT_NOTE)->where('status', Invoice::ISSUED))->get();

        foreach ($credits as $credit) {
            $ledger[$credit->order_line_id]['sent'] -= $credit->units;
        }

        foreach (InvoiceWriteOff::query()->whereIn('order_line_id', $orderLineIds)->get() as $writeOff) {
            $ledger[$writeOff->order_line_id]['written_off'] += $writeOff->units;
        }

        return $ledger;
    }

    /**
     * Lines of sent invoices for one order line that still hold units no credit note has taken back,
     * newest invoice first.
     *
     * @return list<array{line: InvoiceLine, remaining: int}>
     */
    public function creditable(int $orderLineId): array
    {
        $lines = InvoiceLine::query()->where('order_line_id', $orderLineId)->whereNull('credits_line_id')
            ->whereHas('invoice', fn ($invoice) => $invoice->where('kind', Invoice::KIND_INVOICE)->where('status', Invoice::SENT))
            ->orderByDesc('invoice_id')->orderByDesc('id')->get();
        $credited = InvoiceLine::query()->whereIn('credits_line_id', $lines->pluck('id'))
            ->whereHas('invoice', fn ($invoice) => $invoice->where('status', Invoice::ISSUED))->get()->groupBy('credits_line_id');

        $result = [];

        foreach ($lines as $line) {
            $remaining = $line->units - (int) ($credited[$line->id] ?? collect())->sum('units');

            if ($remaining > 0) {
                $result[] = ['line' => $line, 'remaining' => $remaining];
            }
        }

        return $result;
    }

    /**
     * Recipient and terms from a version's invoice schedule block.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return array{name: string|null, email: string|null, days: int}
     */
    public static function termsIn(?array $snapshot): array
    {
        foreach ((array) ($snapshot['parts']['invoices'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'invoice_schedule') {
                $data = (array) ($block['data'] ?? []);
                $recipient = InvoiceScheduleBlock::recipient($data, self::clientDetailsIn($snapshot));

                return ['name' => $recipient['name'], 'email' => $recipient['email'], 'days' => (int) ($data['payment_terms_days'] ?? 14)];
            }
        }

        return ['name' => null, 'email' => null, 'days' => 14];
    }

    /**
     * The client details block of a version, for the main contact.
     *
     * @param  array<string, mixed>|null  $snapshot
     * @return array<string, mixed>
     */
    public static function clientDetailsIn(?array $snapshot): array
    {
        foreach ((array) ($snapshot['parts']['basic_info'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'client_details') {
                return (array) ($block['data'] ?? []);
            }
        }

        return [];
    }
}
