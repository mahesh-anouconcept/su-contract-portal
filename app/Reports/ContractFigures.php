<?php

namespace App\Reports;

use App\Lunar\Models\OrderLine;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use App\Orders\OrderSummary;
use App\Orders\SpendReport;
use Illuminate\Support\Carbon;

/**
 * The figures on the staff contract overview (Task 11B), for the contract the request is working in
 * (ContractContext). Every query is the ordinary scoped one, so it reads that contract and no other:
 * the caller has already checked that the staff member may see it. Money is whole cents, worked out
 * by the same spend rule as the reports (SpendReport::rowsFrom), for the calendar year to date in
 * Sydney. Only orders that are going ahead count.
 */
final class ContractFigures
{
    /**
     * @return array{month: array{orders: int, employer: string, card: string}, year: array{orders: int, employer: string, card: string}, branches: list<list<string>>, items: list<list<string>>}
     */
    public function forCurrentContract(): array
    {
        $today = now('Australia/Sydney');
        $yearStart = $today->copy()->startOfYear();
        $monthKey = $today->format('Y-m');
        $rows = SpendReport::rowsFrom(OrderDetail::query()->with('wearer.account'), RefundRequest::query(), Carbon::parse($yearStart->toDateString()), Carbon::parse($today->toDateString()));

        $month = ['orders' => 0, 'employer' => 0, 'card' => 0];
        $year = ['orders' => 0, 'employer' => 0, 'card' => 0];
        $branches = [];

        foreach ($rows as $row) {
            $this->add($year, $row);

            if ($row['month'] === $monthKey) {
                $this->add($month, $row);
            }

            $branches[$row['branch']] ??= ['orders' => 0, 'cents' => 0];
            $branches[$row['branch']]['orders'] += $row['orders'];
            $branches[$row['branch']]['cents'] += $row['employer_cents'] + $row['card_cents'];
        }

        ksort($branches);

        return [
            'month' => $this->dollars($month),
            'year' => $this->dollars($year),
            'branches' => array_map(fn (string $branch, array $b): array => [$branch, (string) $b['orders'], OrderSummary::dollars($b['cents'])], array_keys($branches), $branches),
            'items' => $this->topItems($yearStart),
        ];
    }

    /**
     * The ten items with the most units on orders going ahead this year (units cancelled after part of an order shipped are not counted).
     *
     * @return list<list<string>>
     */
    private function topItems(Carbon $since): array
    {
        $orders = OrderDetail::query()->select('order_id')->whereIn('state', SpendReport::COUNTED)
            ->where('created_at', '>=', $since->copy()->utc());
        $units = [];

        foreach (OrderLine::query()->select(['id', 'description', 'quantity', 'cancelled'])->where('line_type', 'product')->whereIn('order_id', $orders)->lazyById(1000) as $line) {
            $units[(string) $line->description] = ($units[(string) $line->description] ?? 0) + $line->quantity - $line->cancelled;
        }

        arsort($units);
        $top = [];

        foreach (array_slice($units, 0, 10, true) as $item => $count) {
            $top[] = [(string) $item, (string) $count];
        }

        return $top;
    }

    /**
     * @param  array{orders: int, employer: int, card: int}  $totals
     * @param  array{orders: int, employer_cents: int, card_cents: int}  $row
     */
    private function add(array &$totals, array $row): void
    {
        $totals['orders'] += $row['orders'];
        $totals['employer'] += $row['employer_cents'];
        $totals['card'] += $row['card_cents'];
    }

    /**
     * @param  array{orders: int, employer: int, card: int}  $totals
     * @return array{orders: int, employer: string, card: string}
     */
    private function dollars(array $totals): array
    {
        return ['orders' => $totals['orders'], 'employer' => OrderSummary::dollars($totals['employer']), 'card' => OrderSummary::dollars($totals['card'])];
    }
}
