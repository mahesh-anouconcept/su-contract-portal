<?php

namespace App\Orders;

use App\Enums\OrderState;
use App\Models\Membership;
use App\Models\OrderDetail;
use Illuminate\Support\Carbon;

/**
 * Spend by branch and month, what the employer paid against what people paid by card, for the
 * orders of people the viewer may see (OrderViews::forReports: see down, never sideways).
 *
 * Only orders that are going ahead count: approved, in packing, shipped or delivered. Orders
 * still waiting for payment or approval, and rejected, expired and cancelled ones, are left out.
 * The month is the month the order was placed, in Australia/Sydney. Money is whole cents.
 *
 * @phpstan-type Row array{month: string, branch: string, orders: int, employer_cents: int, card_cents: int}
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
                foreach ($orders as $order) {
                    /** @var OrderDetail $order */
                    $month = $order->created_at->timezone('Australia/Sydney')->format('Y-m');
                    $branch = (string) $order->wearer?->account?->name;
                    $totals[$month][$branch] ??= ['month' => $month, 'branch' => $branch, 'orders' => 0, 'employer_cents' => 0, 'card_cents' => 0];
                    $totals[$month][$branch]['orders']++;
                    $totals[$month][$branch]['employer_cents'] += $order->employer_total_cents;
                    $totals[$month][$branch]['card_cents'] += $order->card_total_cents;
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
        fputcsv($handle, ['Month', 'Branch', 'Orders', 'Employer paid', 'Paid by card', 'Total'], ',', '"', '');

        foreach ($rows as $row) {
            fputcsv($handle, [
                $row['month'],
                self::safe($row['branch']),
                $row['orders'],
                self::plain($row['employer_cents']),
                self::plain($row['card_cents']),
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
