<?php

namespace App\Orders;

use App\ContractEngine\Blocks\InvoiceScheduleBlock;
use App\Models\OrderDetail;
use Carbon\CarbonImmutable;

/**
 * When an order's employer-paid amount may be billed (Task 11A shows it; Task 15 builds the invoices).
 *
 * - The delivery date is the time the portal recorded the move to delivered (the earliest such
 *   state-change row), in Australia/Sydney. It is not the carrier's time.
 * - The cycle (14 or 30 days) is read from the contract version the order was placed under, so a
 *   later change to the contract never moves an order already placed. A version without a cycle
 *   (published before the cycle existed) gives "not set".
 * - Billable from is the delivery date plus the cycle, in whole days.
 * - It covers employer-paid amounts only. Card-paid items are never billed to the employer.
 */
final class BillableFrom
{
    public const TIMEZONE = 'Australia/Sydney';

    public function __construct(
        public readonly ?CarbonImmutable $deliveredAt,
        public readonly ?int $cycleDays,
        public readonly int $employerCents,
        public readonly int $cardCents,
    ) {}

    /** Reads the order as the staff reader loaded it (`delivered_at` selected, `version` and `lines` loaded). `employerCents` is net of cancelled and returned units. */
    public static function of(OrderDetail $order): self
    {
        $raw = $order->getAttribute('delivered_at');
        $delivered = is_string($raw) && $raw !== '' ? CarbonImmutable::parse($raw, config('app.timezone'))->setTimezone(self::TIMEZONE) : null;

        // The staff reader loads the employer lines with cancelled or returned units; elsewhere they are read here inside the order's own contract (the scope stays on and fails closed).
        $lines = $order->relationLoaded('lines') ? $order->lines : $order->lines()->where('payer', 'employer')->where(fn ($units) => $units->where('cancelled', '>', 0)->orWhere('returned', '>', 0))->get();

        return new self($delivered, self::cycleIn($order->version?->snapshot), max(0, $order->employer_total_cents - CancelledUnits::employerCents($lines) - ReturnedUnits::employerCents($lines)), $order->card_total_cents);
    }

    /**
     * The billing cycle in a version snapshot: the first invoice schedule block with 14 or 30 days.
     *
     * @param  array<string, mixed>|null  $snapshot
     */
    public static function cycleIn(?array $snapshot): ?int
    {
        foreach ((array) ($snapshot['parts']['invoices'] ?? []) as $block) {
            if (($block['type'] ?? null) === 'invoice_schedule') {
                $days = $block['data']['billing_cycle_days'] ?? null;

                return is_numeric($days) && array_key_exists((int) $days, InvoiceScheduleBlock::CYCLES) ? (int) $days : null;
            }
        }

        return null;
    }

    /** The first day the employer-paid amount may be billed, or null (not delivered, no cycle, or nothing to bill). */
    public function date(): ?CarbonImmutable
    {
        if ($this->deliveredAt === null || $this->cycleDays === null || $this->employerCents < 1) {
            return null;
        }

        return $this->deliveredAt->startOfDay()->addDays($this->cycleDays);
    }

    /** What the desk shows in the "Billable from" column. */
    public function label(): string
    {
        return match (true) {
            $this->deliveredAt === null => '',
            $this->employerCents < 1 => 'Nothing to bill',
            $this->cycleDays === null => 'Cycle not set',
            default => (string) $this->date()?->format('j M Y'),
        };
    }

    public function deliveredLabel(): string
    {
        return $this->deliveredAt?->format('j M Y, g:ia') ?? '';
    }
}
