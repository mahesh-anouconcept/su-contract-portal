<?php

namespace App\Orders;

use App\Enums\OrderState;
use App\Enums\Payer;
use App\Enums\RefundStatus;
use App\Lunar\Models\OrderLine;
use App\Models\AllowanceEntry;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Spend by branch and month, split by company account, allowance and employee card, for the
 * orders of people the viewer may see (OrderViews::forReports: see down, never sideways).
 *
 * Only orders that are going ahead count: approved, in packing, shipped or delivered. Orders
 * still waiting for payment or approval, and rejected, expired and cancelled ones, are left out.
 * Card spend is what was charged less what was refunded (a refund that is done, or a failed one
 * repaid another way). Employer spend excludes cancelled and returned employer units and includes
 * card units the allowance later covers and the employer owes for. The month is the month the
 * order was placed, in Australia/Sydney. Money is whole cents.
 *
 * @phpstan-type Row array{month: string, branch: string, orders: int, company_cents: int, allowance_cents: int, employer_cents: int, card_cents: int, refunded_cents: int, contract_id?: int}
 * @phpstan-type DisplayRow array{month: string, branch: string, orders: int, employer_cents: int, card_cents: int, refunded_cents: int, company_cents?: int, allowance_cents?: int, contract_id?: int}
 */
final class SpendReport
{
    /** @var list<OrderState> */
    public const COUNTED = [OrderState::Approved, OrderState::SentToShipstation, OrderState::PartiallyShipped, OrderState::Shipped, OrderState::Delivered];

    public const HEADINGS = ['Month', 'Branch', 'Orders', 'Company account', 'Allowance', 'Employee card', 'Refunded', 'Total'];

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
     * @param  Builder<OrderLine>|null  $lines  saved payer split, with the same scope as the orders
     * @param  Builder<AllowanceEntry>|null  $allowanceEntries  allowance reversals, with the same scope as the orders
     * @param  string  $bucket  the date format of the row's `month` key: 'Y-m' for months (the default), 'Y-m-d' for days
     * @return list<Row>
     */
    public static function rowsFrom(Builder $orders, Builder $refunds, ?Carbon $from = null, ?Carbon $until = null, bool $byContract = false, ?Builder $lines = null, ?Builder $allowanceEntries = null, string $bucket = 'Y-m'): array
    {
        $totals = [];
        $orders->whereIn('state', self::COUNTED)
            ->when($from !== null, fn ($query) => $query->where('created_at', '>=', $from?->copy()->shiftTimezone('Australia/Sydney')->startOfDay()->utc()))
            ->when($until !== null, fn ($query) => $query->where('created_at', '<=', $until?->copy()->shiftTimezone('Australia/Sydney')->endOfDay()->utc()))
            ->chunkById(500, function ($orders) use (&$totals, $refunds, $byContract, $lines, $allowanceEntries, $bucket): void {
                $orderIds = $orders->pluck('order_id');
                $repaid = (clone $refunds)->whereIn('order_id', $orderIds)
                    ->where(fn ($query) => $query->where('status', RefundStatus::Done->value)->orWhereNotNull('alternative_refund_recorded_at'))
                    ->get(['order_id', 'amount_cents'])->groupBy('order_id')->map->sum('amount_cents');

                $funded = ($lines === null ? OrderLine::query() : (clone $lines))->whereIn('order_id', $orderIds)
                    ->where(fn (Builder $query) => $query->where('payer', Payer::Employer->value)->orWhere('employer_units', '>', 0))
                    ->get(['id', 'order_id', 'payer', 'allowance_group_id', 'total', 'unit_price', 'cancelled', 'returned', 'shipped', 'employer_units']);
                $covered = $funded->where('payer', Payer::Employee->value);
                $givenBack = $covered->isEmpty() ? collect() : ($allowanceEntries === null ? AllowanceEntry::query() : (clone $allowanceEntries))
                    ->where('type', AllowanceEntry::RETURN)->whereIn('order_line_id', $covered->modelKeys())
                    ->get(['order_line_id'])->groupBy('order_line_id')->map->count();
                $coveredByOrder = $covered->groupBy('order_id')->map(fn ($group): int => $group->sum(
                    fn (OrderLine $line): int => $line->unit_price * CoveredUnits::billable($line, $givenBack[$line->id] ?? 0),
                ));
                $employerLines = $funded->where('payer', Payer::Employer->value)->groupBy('order_id');

                foreach ($orders as $order) {
                    /** @var OrderDetail $order */
                    $month = $order->created_at->timezone('Australia/Sydney')->format($bucket);
                    $branch = (string) $order->wearer?->account?->name;
                    $group = $byContract ? $order->contract_id.'|'.$branch : $branch;
                    $totals[$month][$group] ??= ['month' => $month, 'branch' => $branch, 'orders' => 0, 'company_cents' => 0, 'allowance_cents' => 0, 'employer_cents' => 0, 'card_cents' => 0, 'refunded_cents' => 0]
                        + ($byContract ? ['contract_id' => (int) $order->contract_id] : []);

                    [$company, $allowance] = self::employerSpend($order, $employerLines->get($order->order_id, collect()));
                    $allowance += $coveredByOrder[$order->order_id] ?? 0;
                    $totals[$month][$group]['orders']++;
                    $totals[$month][$group]['company_cents'] += $company;
                    $totals[$month][$group]['allowance_cents'] += $allowance;
                    $totals[$month][$group]['employer_cents'] += $company + $allowance;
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
     * The order's saved employer total includes both sources. The allowance group on each line
     * identifies the part funded by an allowance at checkout.
     *
     * @param  Collection<int, OrderLine>  $lines
     * @return array{int, int} company account, allowance
     */
    private static function employerSpend(OrderDetail $order, Collection $lines): array
    {
        [$allowance, $company] = $lines->partition(fn (OrderLine $line): bool => $line->allowance_group_id !== null);
        $allowanceTotal = $allowance->sum('total');

        return [
            $order->employer_total_cents - $allowanceTotal - CancelledUnits::employerCents($company) - ReturnedUnits::employerCents($company),
            $allowanceTotal - CancelledUnits::employerCents($allowance) - ReturnedUnits::employerCents($allowance),
        ];
    }

    /**
     * Rows from before the payer breakdown can still be formatted with their combined employer amount.
     *
     * @param  DisplayRow  $row
     * @return list<string>
     */
    public static function cells(array $row, bool $csv): array
    {
        $money = $csv ? self::plain(...) : OrderSummary::dollars(...);

        return [
            $csv ? $row['month'] : Carbon::createFromFormat('Y-m-d', $row['month'].'-01')->format('F Y'),
            $row['branch'],
            (string) $row['orders'],
            $money($row['company_cents'] ?? $row['employer_cents']),
            $money($row['allowance_cents'] ?? 0),
            $money($row['card_cents']),
            $money($row['refunded_cents']),
            $money($row['employer_cents'] + $row['card_cents']),
        ];
    }

    /**
     * The rows as CSV text (dollars, one line per branch and month).
     *
     * @param  list<DisplayRow>  $rows
     */
    public static function csv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, self::HEADINGS, ',', '"', '');

        foreach ($rows as $row) {
            $row['branch'] = self::safe($row['branch']);
            fputcsv($handle, self::cells($row, true), ',', '"', '');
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
