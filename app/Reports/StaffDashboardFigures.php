<?php

namespace App\Reports;

use App\Auth\StaffContracts;
use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Models\OrderDetail;
use App\Models\ShipStationSyncState;
use App\Orders\StaffOrderReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Lunar\Admin\Models\Staff;

/**
 * The numbers on the staff dashboard. Every figure reads through StaffInboxReader and StaffOrderReader,
 * so a limited person's counts, totals and chart cover only the contracts they may see, and a tile counts
 * the same query as the list it opens. Money is whole cents from the database; only the chart turns it
 * into dollars for drawing. The needs-attention counts are kept for 60 seconds for each person and
 * contract choice, never shared between people.
 *
 * @phpstan-type Kpi array{label: string, cents: int|null, count: int|null, change: float|null, note: string}
 */
final class StaffDashboardFigures
{
    /** Orders that count as sales: placed and not ended without shipping. */
    private const SALES_STATES = [OrderState::AwaitingApproval, OrderState::Approved, OrderState::SentToShipstation, OrderState::PartiallyShipped, OrderState::Shipped, OrderState::Delivered];

    /** The most contracts drawn as their own line; the rest are added together as "Other". */
    private const CHART_CONTRACTS = 6;

    public function __construct(private readonly StaffInboxReader $inbox, private readonly StaffOrderReader $orders) {}

    /**
     * What needs a person now. Not tied to the date range: it is the work waiting today.
     *
     * @return array{us: int, client: int, to_ship: int, payment_failed: int, returns_to_inspect: int, invoices_overdue: int, shipstation_errors: int}
     */
    public function attention(DashboardPeriod $period, ?Staff $staff = null): array
    {
        $staff ??= StaffContracts::signedIn();
        $key = 'staff-dashboard:attention:'.($staff?->getKey() ?? 0).':'.md5(json_encode(StaffContracts::ids($staff)).'|'.$period->contractId);

        return Cache::remember($key, 60, fn (): array => [
            'us' => $this->inbox->approvals('us', $period->contractId, $staff)->count(),
            'client' => $this->inbox->approvals('client', $period->contractId, $staff)->count(),
            'to_ship' => $this->inbox->orders('to_ship', $period->contractId, $staff)->count(),
            'payment_failed' => $this->inbox->orders('payment_failed', $period->contractId, $staff)->count(),
            'returns_to_inspect' => $this->inbox->returns('to_inspect', $period->contractId, $staff)->count(),
            'invoices_overdue' => $this->inbox->invoices('overdue', $period->contractId, $staff)->count(),
            'shipstation_errors' => ShipStationSyncState::query()->where('name', ShipStationSyncState::SHIPMENTS)->whereNotNull('last_error')->count(),
        ]);
    }

    /**
     * Sales ex GST, orders and average order value for the range, with the change against the range before
     * it, and what customers still owe (not tied to the range).
     *
     * @return array{sales: array{cents: int, change: float|null}, orders: array{count: int, change: float|null}, average: array{cents: int, change: float|null}, receivables: array{cents: int, count: int}}
     */
    public function kpis(DashboardPeriod $period, ?Staff $staff = null): array
    {
        $now = $this->totals($period, $staff);
        $before = $this->totals($period->previous(), $staff);
        $invoices = $this->inbox->invoices('issued', $period->contractId, $staff);
        $owed = array_filter($this->inbox->balances($invoices), fn (int $cents): bool => $cents > 0);

        return [
            'sales' => ['cents' => $now['sales'], 'change' => self::change($now['sales'], $before['sales'])],
            'orders' => ['count' => $now['orders'], 'change' => self::change($now['orders'], $before['orders'])],
            'average' => ['cents' => $now['average'], 'change' => self::change($now['average'], $before['average'])],
            'receivables' => ['cents' => array_sum($owed), 'count' => count($owed)],
        ];
    }

    /**
     * Sales ex GST over time, one line for each of the biggest contracts. Days for a range up to about two
     * months, months after that. Values are dollars, for drawing only.
     *
     * @return array{labels: list<string>, datasets: list<array{label: string, data: list<float>}>}
     */
    public function salesByContract(DashboardPeriod $period, ?Staff $staff = null): array
    {
        $daily = $period->days() <= 62;
        $labels = [];
        $cursor = $daily ? $period->from : $period->from->startOfMonth();

        while ($cursor->lte($period->until)) {
            $labels[$cursor->format($daily ? 'Y-m-d' : 'Y-m')] = $cursor->format($daily ? 'j M' : 'M Y');
            $cursor = $daily ? $cursor->addDay() : $cursor->addMonthNoOverflow();
        }

        /** @var array<int, array<string, int>> $cents contract id => bucket => cents */
        $cents = [];

        foreach ($this->salesQuery($period, $staff)->cursor() as $order) {
            $bucket = CarbonImmutable::parse($order->submitted_at)->setTimezone(DashboardPeriod::TZ)->format($daily ? 'Y-m-d' : 'Y-m');
            $cents[$order->contract_id][$bucket] = ($cents[$order->contract_id][$bucket] ?? 0) + self::exGst($order->employer_total_cents, $order->card_total_cents, $order->gst_total_cents);
        }

        $names = StaffContracts::query($staff)->whereKey(array_keys($cents))->pluck('name', 'id');
        uasort($cents, fn (array $a, array $b): int => array_sum($b) <=> array_sum($a));
        $lines = [];

        foreach (array_keys($labels) as $bucket) {
            $rank = 0;

            foreach ($cents as $contractId => $buckets) {
                $name = $rank++ < self::CHART_CONTRACTS ? (string) ($names[$contractId] ?? 'Contract '.$contractId) : 'Other';
                $lines[$name][$bucket] = ($lines[$name][$bucket] ?? 0) + ($buckets[$bucket] ?? 0);
            }
        }

        $datasets = [];

        foreach ($lines as $name => $values) {
            $datasets[] = ['label' => $name, 'data' => array_map(fn (string $bucket): float => round(($values[$bucket] ?? 0) / 100, 2), array_keys($labels))];
        }

        return ['labels' => array_values($labels), 'datasets' => $datasets];
    }

    /**
     * The newest orders.
     *
     * @return Collection<int, OrderDetail>
     */
    public function latestOrders(DashboardPeriod $period, ?Staff $staff = null, int $limit = 8): Collection
    {
        return $this->inbox->orders('all', $period->contractId, $staff)->orderByDesc('order_details.order_id')->limit($limit)->get();
    }

    /**
     * Live and ending contracts, soonest ending first, with the work waiting in each.
     *
     * @return list<array{id: int, name: string, status: ContractStatus, ends_on: CarbonImmutable|null, days_left: int|null, waiting: int, overdue: int}>
     */
    public function contractHealth(DashboardPeriod $period, ?Staff $staff = null, int $limit = 8): array
    {
        $contracts = StaffContracts::query($staff)->whereIn('status', [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Draft])
            ->when($period->contractId !== null, fn ($q) => $q->whereKey($period->contractId))
            ->get()->sortBy([fn ($a, $b): int => ($a->ends_on === null) <=> ($b->ends_on === null), fn ($a, $b): int => $a->ends_on <=> $b->ends_on, ['name', 'asc']])->take($limit);
        $waiting = $this->inbox->approvals('us', $period->contractId, $staff)->reorder()->setEagerLoads([])->pluck('order_details.contract_id')->countBy();
        $overdue = $this->inbox->invoices('overdue', $period->contractId, $staff)->reorder()->setEagerLoads([])->pluck('invoices.contract_id')->countBy();
        $today = CarbonImmutable::now(DashboardPeriod::TZ)->startOfDay();

        return $contracts->map(fn ($contract): array => [
            'id' => (int) $contract->id,
            'name' => $contract->name,
            'status' => $contract->status,
            'ends_on' => $contract->ends_on === null ? null : CarbonImmutable::parse($contract->ends_on->toDateString(), DashboardPeriod::TZ),
            'days_left' => $contract->ends_on === null ? null : (int) $today->diffInDays(CarbonImmutable::parse($contract->ends_on->toDateString(), DashboardPeriod::TZ), false),
            'waiting' => (int) ($waiting[$contract->id] ?? 0),
            'overdue' => (int) ($overdue[$contract->id] ?? 0),
        ])->all();
    }

    /** @return array{sales: int, orders: int, average: int} */
    private function totals(DashboardPeriod $period, ?Staff $staff): array
    {
        $sales = 0;
        $count = 0;

        foreach ($this->salesQuery($period, $staff)->cursor() as $order) {
            $sales += self::exGst($order->employer_total_cents, $order->card_total_cents, $order->gst_total_cents);
            $count++;
        }

        return ['sales' => $sales, 'orders' => $count, 'average' => $count === 0 ? 0 : intdiv($sales, $count)];
    }

    /** @return Builder<OrderDetail> only what the sums need, no related records */
    private function salesQuery(DashboardPeriod $period, ?Staff $staff)
    {
        return $this->orders->orders($staff)->setEagerLoads([])
            ->select(['order_details.order_id', 'order_details.contract_id', 'order_details.submitted_at', 'order_details.employer_total_cents', 'order_details.card_total_cents', 'order_details.gst_total_cents'])
            ->when($period->contractId !== null, fn ($q) => $q->where('order_details.contract_id', $period->contractId))
            ->whereIn('order_details.state', array_map(fn (OrderState $state): string => $state->value, self::SALES_STATES))
            ->whereBetween('order_details.submitted_at', [$period->startUtc(), $period->endUtc()]);
    }

    private static function exGst(int $employerCents, int $cardCents, int $gstCents): int
    {
        return $employerCents + $cardCents - $gstCents;
    }

    /** Percent change from $before to $now, or null when there was nothing before to compare with. */
    private static function change(int $now, int $before): ?float
    {
        return $before === 0 ? null : round(($now - $before) / $before * 100, 1);
    }
}
