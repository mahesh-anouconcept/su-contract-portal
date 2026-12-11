<?php

namespace App\Reports;

use App\Audit\ActivityLog;
use App\Auth\StaffContracts;
use App\Enums\ContractStatus;
use App\Models\Audit;
use App\Models\OrderDetail;
use App\Models\ShipStationSyncState;
use App\Orders\SpendReport;
use App\Orders\StaffOrderReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Lunar\Admin\Models\Staff;

/**
 * The numbers on the staff dashboard. Every figure reads through the staff readers (StaffInboxReader,
 * StaffReportReader, StaffOrderReader, ActivityLog), so a limited person's counts, totals, chart and
 * panels cover only the contracts they may see, and a tile counts the same query as the list it opens.
 *
 * Sales are the spend report's rule (SpendReport::rowsFrom through StaffReportReader::spend): approved and later
 * orders only, card spend net of refunds, cancelled and returned units netted, by the day the order was placed in
 * Sydney. The spend report holds GST-inclusive cents, so ex-GST sales take out the GST share the same orders
 * carry. Money is whole cents; only the chart turns it into dollars, for drawing. The needs-attention counts
 * are kept for 60 seconds for each person and contract choice, never shared between people.
 */
final class StaffDashboardFigures
{
    /** The most contracts drawn as their own line; the rest are added together as "Other". */
    private const CHART_CONTRACTS = 6;

    public function __construct(
        private readonly StaffInboxReader $inbox,
        private readonly StaffOrderReader $orders,
        private readonly StaffReportReader $reports,
        private readonly ActivityLog $activity,
    ) {}

    /**
     * What needs a person now. Not tied to the date range: it is the work waiting today.
     *
     * @return array{us: int, client: int, to_ship: int, payment_failed: int, refunds_failed: int, returns_to_inspect: int, invoices_overdue: int, shipstation_errors: int}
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
            'refunds_failed' => $this->inbox->orders('refund_failed', $period->contractId, $staff)->count(),
            'returns_to_inspect' => $this->inbox->returns('to_inspect', $period->contractId, $staff)->count(),
            'invoices_overdue' => $this->inbox->invoices('overdue', $period->contractId, $staff)->count(),
            'shipstation_errors' => ShipStationSyncState::query()->where('name', ShipStationSyncState::SHIPMENTS)->whereNotNull('last_error')->count(),
        ]);
    }

    /**
     * Net sales ex GST, orders and average order value for the range, with the change against the range before
     * it, and what customers still owe (not tied to the range). `sales.gross_cents` is the spend report's own
     * total (GST included) for the same range.
     *
     * @return array{sales: array{cents: int, gross_cents: int, change: float|null}, orders: array{count: int, change: float|null}, average: array{cents: int, change: float|null}, receivables: array{cents: int, count: int}}
     */
    public function kpis(DashboardPeriod $period, ?Staff $staff = null): array
    {
        $now = $this->spend($period, $staff);
        $before = $this->spend($period->previous(), $staff);
        $invoices = $this->inbox->invoices('issued', $period->contractId, $staff);
        $owed = array_filter($this->inbox->balances($invoices), fn (int $cents): bool => $cents > 0);

        return [
            'sales' => ['cents' => $now['ex_gst'], 'gross_cents' => $now['gross'], 'change' => self::change($now['ex_gst'], $before['ex_gst'])],
            'orders' => ['count' => $now['orders'], 'change' => self::change($now['orders'], $before['orders'])],
            'average' => ['cents' => $now['average'], 'change' => self::change($now['average'], $before['average'])],
            'receivables' => ['cents' => array_sum($owed), 'count' => count($owed)],
        ];
    }

    /**
     * Who paid for the range, from the spend report's payer split (GST included).
     *
     * @return array{company: int, allowance: int, card: int}
     */
    public function whoPaid(DashboardPeriod $period, ?Staff $staff = null): array
    {
        $spend = $this->spend($period, $staff);

        return ['company' => $spend['company'], 'allowance' => $spend['allowance'], 'card' => $spend['card']];
    }

    /**
     * Net sales ex GST over time, one line for each of the biggest contracts. Days for a range up to about two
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
            $labels[$cursor->format($daily ? 'Y-m-d' : 'Y-m')] = $cursor->format($daily ? 'd/m' : 'M Y');
            $cursor = $daily ? $cursor->addDay() : $cursor->addMonthNoOverflow();
        }

        $gstShare = $this->gstShare($period, $staff);
        /** @var array<int, array<string, int>> $cents contract id => bucket => cents */
        $cents = [];

        foreach ($this->reports->spend($staff, $period->contractId, $this->day($period->from), $this->day($period->until), $daily ? 'Y-m-d' : 'Y-m') as $row) {
            $id = (int) ($row['contract_id'] ?? 0);
            $cents[$id][$row['month']] = ($cents[$id][$row['month']] ?? 0) + $row['employer_cents'] + $row['card_cents'];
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
            $datasets[] = ['label' => $name, 'data' => array_map(fn (string $bucket): float => round(self::exGst($values[$bucket] ?? 0, $gstShare) / 100, 2), array_keys($labels))];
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
     * Most ordered products in the range.
     *
     * @return list<array{name: string, option: string|null, units: int}>
     */
    public function topProducts(DashboardPeriod $period, ?Staff $staff = null): array
    {
        return $this->inbox->topProducts($period, $staff);
    }

    /**
     * The newest changes in the contracts the person may see, as plain sentences.
     *
     * @return list<array{text: string, contract: string|null, when: CarbonImmutable}>
     */
    public function recentActivity(DashboardPeriod $period, ?Staff $staff = null, int $limit = 6): array
    {
        $audits = $this->activity->forStaff($staff)->when($period->contractId !== null, fn ($q) => $q->where('audits.contract_id', $period->contractId))->limit($limit)->get();
        $names = StaffContracts::query($staff)->whereKey($audits->map(fn (Audit $audit): mixed => $audit->getAttribute('contract_id'))->filter()->unique()->all())->pluck('name', 'id');

        $records = $this->inbox->recordNames($audits, $staff);

        return $audits->map(fn (Audit $audit): array => [
            'text' => ActivityLog::actorName($audit).' '.strtolower(ActivityLog::eventLabel($audit)).' '.($records[$audit->auditable_type.'|'.$audit->auditable_id] ?? strtolower(ActivityLog::recordLabel($audit))),
            'contract' => ($id = $audit->getAttribute('contract_id')) === null ? null : ($names[$id] ?? null),
            'when' => CarbonImmutable::parse($audit->created_at),
        ])->all();
    }

    /**
     * Live, ending and draft contracts, soonest ending first, with the work waiting in each and how far set-up is.
     *
     * @return list<array{id: int, name: string, status: ContractStatus, ends_on: CarbonImmutable|null, days_left: int|null, waiting: int, overdue: int, progress: int}>
     */
    public function contractHealth(DashboardPeriod $period, ?Staff $staff = null, int $limit = 8): array
    {
        $contracts = StaffContracts::query($staff)->whereIn('status', [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Draft])
            ->when($period->contractId !== null, fn ($q) => $q->whereKey($period->contractId))
            ->get()->sortBy([fn ($a, $b): int => ($a->ends_on === null) <=> ($b->ends_on === null), fn ($a, $b): int => $a->ends_on <=> $b->ends_on, ['name', 'asc']])->take($limit);
        $waiting = $this->inbox->approvals('us', $period->contractId, $staff)->reorder()->setEagerLoads([])->pluck('order_details.contract_id')->countBy();
        $overdue = $this->inbox->invoices('overdue', $period->contractId, $staff)->reorder()->setEagerLoads([])->pluck('invoices.contract_id')->countBy();
        $progress = $this->inbox->setupProgress($contracts->modelKeys(), $staff);
        $today = CarbonImmutable::now(DashboardPeriod::TZ)->startOfDay();

        return $contracts->map(fn ($contract): array => [
            'id' => (int) $contract->id,
            'name' => $contract->name,
            'status' => $contract->status,
            'ends_on' => $contract->ends_on === null ? null : CarbonImmutable::parse($contract->ends_on->toDateString(), DashboardPeriod::TZ),
            'days_left' => $contract->ends_on === null ? null : (int) $today->diffInDays(CarbonImmutable::parse($contract->ends_on->toDateString(), DashboardPeriod::TZ), false),
            'waiting' => (int) ($waiting[$contract->id] ?? 0),
            'overdue' => (int) ($overdue[$contract->id] ?? 0),
            'progress' => $progress[$contract->id] ?? 0,
        ])->all();
    }

    /**
     * The spend report's totals for the range.
     *
     * @return array{gross: int, ex_gst: int, orders: int, average: int, company: int, allowance: int, card: int}
     */
    private function spend(DashboardPeriod $period, ?Staff $staff): array
    {
        $total = ['gross' => 0, 'orders' => 0, 'company' => 0, 'allowance' => 0, 'card' => 0];

        foreach ($this->reports->spend($staff, $period->contractId, $this->day($period->from), $this->day($period->until)) as $row) {
            $total['gross'] += $row['employer_cents'] + $row['card_cents'];
            $total['orders'] += $row['orders'];
            $total['company'] += $row['company_cents'];
            $total['allowance'] += $row['allowance_cents'];
            $total['card'] += $row['card_cents'];
        }

        $exGst = self::exGst($total['gross'], $this->gstShare($period, $staff));

        return [...$total, 'ex_gst' => $exGst, 'average' => $total['orders'] === 0 ? 0 : intdiv($exGst, $total['orders'])];
    }

    /**
     * The GST share of what the counted orders in the range charged: GST cents over total cents, as a pair.
     *
     * @return array{int, int} [gst cents, total cents]
     */
    private function gstShare(DashboardPeriod $period, ?Staff $staff): array
    {
        $gst = 0;
        $total = 0;

        $orders = $this->orders->orders($staff)->setEagerLoads([])->reorder()
            ->select(['order_details.order_id', 'order_details.employer_total_cents', 'order_details.card_total_cents', 'order_details.gst_total_cents'])
            ->whereIn('order_details.state', array_map(fn ($state) => $state->value, SpendReport::COUNTED))
            ->whereBetween('order_details.created_at', [$period->startUtc(), $period->endUtc()])
            ->when($period->contractId !== null, fn ($q) => $q->where('order_details.contract_id', $period->contractId));

        foreach ($orders->cursor() as $order) {
            $gst += $order->gst_total_cents;
            $total += $order->employer_total_cents + $order->card_total_cents;
        }

        return [$gst, $total];
    }

    /** @param  array{int, int}  $share */
    private static function exGst(int $cents, array $share): int
    {
        return $share[1] === 0 ? $cents : $cents - (int) round($cents * $share[0] / $share[1]);
    }

    private function day(CarbonImmutable $day): Carbon
    {
        return Carbon::parse($day->format('Y-m-d'));
    }

    /** Percent change from $before to $now, or null when there was nothing before to compare with. */
    private static function change(int $now, int $before): ?float
    {
        return $before === 0 ? null : round(($now - $before) / $before * 100, 1);
    }
}
