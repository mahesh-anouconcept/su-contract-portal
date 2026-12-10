<?php

namespace App\Orders;

use App\Enums\OrderState;
use App\Enums\RefundStatus;
use App\Lunar\Models\OrderLine;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use Illuminate\Support\Carbon;

/**
 * Spend by branch and month, what the employer paid against what people paid by card, for the
 * orders of people the viewer may see (OrderViews::forReports: see down, never sideways).
 *
 * Only orders that are going ahead count: approved, in packing, shipped or delivered. Orders
 * still waiting for payment or approval, and rejected, expired and cancelled ones, are left out.
 * Card spend is what was charged less what was refunded (a refund that is done, or a failed one
 * repaid another way). Units cancelled after part of an order shipped are left out of the employer's
 * spend (their card money comes back as refunds). The month is the month the order was placed, in Australia/Sydney. Money is whole cents.
 *
 * @phpstan-type Row array{month: string, branch: string, orders: int, employer_cents: int, card_cents: int, refunded_cents: int}
 */
final class SpendReport
{
    /** @var list<OrderState> */
    public const COUNTED = [OrderState::Approved, OrderState::SentToShipstation, OrderState::PartiallyShipped, OrderState::Shipped, OrderState::Delivered];

    public function __construct(private readonly OrderViews $views) {}

    /**
     * @return list<Row> oldest month first, then branch name
     */
    public function rows(?Membership $me, ?Carbon $from = null, ?Carbon $until = null): array
    {
        $totals = [];
        $this->views->forReports($me)->with('wearer.account')->whereIn('state', self::COUNTED)
            ->when($from !== null, fn ($query) => $query->where('created_at', '>=', $from?->copy()->shiftTimezone('Australia/Sydney')->startOfDay()->utc()))
            ->when($until !== null, fn ($query) => $query->where('created_at', '<=', $until?->copy()->shiftTimezone('Australia/Sydney')->endOfDay()->utc()))
            ->chunkById(500, function ($orders) use (&$totals): void {
                $refunds = RefundRequest::query()->whereIn('order_id', $orders->pluck('order_id'))
                    ->where(fn ($query) => $query->where('status', RefundStatus::Done->value)->orWhereNotNull('alternative_refund_recorded_at'))
                    ->get(['order_id', 'amount_cents'])->groupBy('order_id')->map->sum('amount_cents');

                $cancelled = OrderLine::query()->whereIn('order_id', $orders->pluck('order_id'))->where('payer', 'employer')->where('cancelled', '>', 0)->get()
                    ->groupBy('order_id')->map(fn ($lines): int => (int) $lines->sum(fn (OrderLine $line): int => PlacedLine::unshippedValue($line->total, $line->quantity, $line->shipped)));

                foreach ($orders as $order) {
                    /** @var OrderDetail $order */
                    $month = $order->created_at->timezone('Australia/Sydney')->format('Y-m');
                    $branch = (string) $order->wearer?->account?->name;
                    $totals[$month][$branch] ??= ['month' => $month, 'branch' => $branch, 'orders' => 0, 'employer_cents' => 0, 'card_cents' => 0, 'refunded_cents' => 0];
                    $totals[$month][$branch]['orders']++;
                    $totals[$month][$branch]['employer_cents'] += $order->employer_total_cents - (int) ($cancelled[$order->order_id] ?? 0);
                    $refunded = min((int) ($refunds[$order->order_id] ?? 0), $order->card_total_cents);
                    $totals[$month][$branch]['card_cents'] += $order->card_total_cents - $refunded;
                    $totals[$month][$branch]['refunded_cents'] += $refunded;
                }
            });

        ksort($totals);
        $rows = [];

        foreach ($totals as $branches) {
            ksort($branches);
            array_push($rows, ...array_values($branches));
        }

        return $rows;
    }

    /**
     * The rows as CSV text (dollars, one line per branch and month).
     *
     * @param  list<Row>  $rows
     */
    public static function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['Month', 'Branch', 'Orders', 'Employer paid', 'Paid by card', 'Refunded', 'Total'], ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($handle, [
                $row['month'],
                self::safe($row['branch']),
                $row['orders'],
                self::plain($row['employer_cents']),
                self::plain($row['card_cents']),
                self::plain($row['refunded_cents']),
                self::plain($row['employer_cents'] + $row['card_cents']),
            ], ',', '"', '');
        }

        rewind($handle);

        return (string) stream_get_contents($handle);
    }

    /** Whole cents as plain dollars for a spreadsheet, for example 22.00. */
    public static function plain(int $cents): string
    {
        return ltrim(OrderSummary::dollars($cents), '$');
    }

    /** Keeps a spreadsheet from running a typed name as a formula. */
    public static function safe(string $text): string
    {
        return preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
    }
}
