<?php

namespace App\Orders;

use App\Enums\OrderState;
use App\Enums\RefundStatus;
use App\Lunar\Models\OrderLine;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Spend by branch and month, what the employer paid against what people paid by card, for the
 * orders of people the viewer may see (OrderViews::forReports: see down, never sideways).
 *
 * Only orders that are going ahead count: approved, in packing, shipped or delivered. Orders
 * still waiting for payment or approval, and rejected, expired and cancelled ones, are left out.
 * Card spend is what was charged less what was refunded (a refund that is done, or a failed one
 * repaid another way). Units cancelled after part of an order shipped, and units the employer's lines had returned
 * (Task 16B), are left out of the employer's spend, so the report matches the invoices (card money comes back as refunds). The month is the month the order was placed, in Australia/Sydney. Money is whole cents.
 *
 * @phpstan-type Row array{month: string, branch: string, orders: int, employer_cents: int, card_cents: int, refunded_cents: int, contract_id?: int}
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
        return self::rowsFrom($this->views->forReports($me)->with('wearer.account'), RefundRequest::query(), $from, $until);
    }

    /**
     * The one spend rule, shared by the client report and the staff reports (Task 11B): the counted
     * states only, card spend net of refunds, by the Sydney month the order was placed. The caller
     * decides which orders may be read (its own contract scope or limit) and passes a refund query
     * with the same reach. The orders must load `wearer.account` themselves, with the same scope
     * handling, because this rule never lifts a contract scope itself.
     *
     * With $byContract, each row also holds `contract_id` and rows are grouped by it, so staff who
     * read several contracts never mix two contracts' branches of the same name.
     *
     * @param  Builder<OrderDetail>  $orders
     * @param  Builder<RefundRequest>  $refunds
     * @param  Builder<OrderLine>|null  $lines  where the cancelled and returned units are read, with the same scope handling as the orders (the viewer's own contract scope when null)
     * @return list<Row>
     */
    public static function rowsFrom(Builder $orders, Builder $refunds, ?Carbon $from = null, ?Carbon $until = null, bool $byContract = false, ?Builder $lines = null): array
    {
        $totals = [];
        $orders->whereIn('state', self::COUNTED)
            ->when($from !== null, fn ($query) => $query->where('created_at', '>=', $from?->copy()->shiftTimezone('Australia/Sydney')->startOfDay()->utc()))
            ->when($until !== null, fn ($query) => $query->where('created_at', '<=', $until?->copy()->shiftTimezone('Australia/Sydney')->endOfDay()->utc()))
            ->chunkById(500, function ($orders) use (&$totals, $refunds, $byContract, $lines): void {
                $repaid = (clone $refunds)->whereIn('order_id', $orders->pluck('order_id'))
                    ->where(fn ($query) => $query->where('status', RefundStatus::Done->value)->orWhereNotNull('alternative_refund_recorded_at'))
                    ->get(['order_id', 'amount_cents'])->groupBy('order_id')->map->sum('amount_cents');

                $cancelled = ($lines === null ? OrderLine::query() : (clone $lines))->whereIn('order_id', $orders->pluck('order_id'))->where('payer', 'employer')->where(fn ($units) => $units->where('cancelled', '>', 0)->orWhere('returned', '>', 0))->get()
                    ->groupBy('order_id')->map(fn ($lines): int => CancelledUnits::employerCents($lines) + ReturnedUnits::employerCents($lines));

                foreach ($orders as $order) {
                    /** @var OrderDetail $order */
                    $month = $order->created_at->timezone('Australia/Sydney')->format('Y-m');
                    $branch = (string) $order->wearer?->account?->name;
                    $group = $byContract ? $order->contract_id.'|'.$branch : $branch;
                    $totals[$month][$group] ??= ['month' => $month, 'branch' => $branch, 'orders' => 0, 'employer_cents' => 0, 'card_cents' => 0, 'refunded_cents' => 0]
                        + ($byContract ? ['contract_id' => (int) $order->contract_id] : []);
                    $totals[$month][$group]['orders']++;
                    $totals[$month][$group]['employer_cents'] += $order->employer_total_cents - (int) ($cancelled[$order->order_id] ?? 0);
                    $refunded = min((int) ($repaid[$order->order_id] ?? 0), $order->card_total_cents);
                    $totals[$month][$group]['card_cents'] += $order->card_total_cents - $refunded;
                    $totals[$month][$group]['refunded_cents'] += $refunded;
                }
            });

        ksort($totals);
        $rows = [];

        foreach ($totals as $groups) {
            ksort($groups);
            array_push($rows, ...array_values($groups));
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
