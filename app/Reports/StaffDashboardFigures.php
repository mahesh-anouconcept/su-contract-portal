<?php

namespace App\Reports;

use App\Audit\ActivityLog;
use App\Auth\StaffContracts;
use App\ContractEngine\ContractDates;
use App\Enums\ContractStatus;
use App\Filament\Staff\Resources\Products\ProductScreen;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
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
use Lunar\Models\ProductOptionValue;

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

    /** Returns should be inspected within this many days (Figma "past the 5-day target"). */
    public const RETURN_TARGET_DAYS = 5;

    public function __construct(
        private readonly StaffInboxReader $inbox,
        private readonly StaffOrderReader $orders,
        private readonly StaffReportReader $reports,
        private readonly ActivityLog $activity,
    ) {}

    /**
     * What needs a person now. Not tied to the date range: it is the work waiting today.
     *
     * `us_oldest_days` and `us_contracts` describe the orders waiting for us, `payment_failed_cents` is the card
     * money of the failed payments, `returns_late` the returns to inspect that are past the target, and `low_stock`
     * and `no_admin` the Figma "Low stock sizes" and "Contracts without a main admin" rows.
     *
     * @return array{us: int, client: int, to_ship: int, payment_failed: int, refunds_failed: int, returns_to_inspect: int, invoices_overdue: int, shipstation_errors: int, us_oldest_days: int, us_contracts: int, payment_failed_cents: int, returns_late: int, low_stock: array{count: int, note: string}, no_admin: array{count: int, note: string}}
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
            ...$this->attentionDetails($period, $staff),
        ]);
    }

    /**
     * The second lines of the needs-attention rows (Figma 13:336): how old the oldest approval is, the money at risk
     * in failed card payments, the returns past the five-day target, the sizes running low and the contracts that
     * have nobody to approve for the client.
     *
     * @return array{us_oldest_days: int, us_contracts: int, payment_failed_cents: int, returns_late: int, low_stock: array{count: int, note: string}, no_admin: array{count: int, note: string}}
     */
    private function attentionDetails(DashboardPeriod $period, ?Staff $staff): array
    {
        $waiting = $this->inbox->approvals('us', $period->contractId, $staff)->reorder()->setEagerLoads([]);
        $oldest = (clone $waiting)->min('order_details.created_at');
        $today = CarbonImmutable::now(DashboardPeriod::TZ)->startOfDay();

        return [
            'us_oldest_days' => $oldest === null ? 0 : max(0, (int) $today->diffInDays(CarbonImmutable::parse($oldest)->setTimezone(DashboardPeriod::TZ)->startOfDay())),
            'us_contracts' => (clone $waiting)->distinct()->count('order_details.contract_id'),
            'payment_failed_cents' => (int) $this->inbox->orders('payment_failed', $period->contractId, $staff)->reorder()->setEagerLoads([])->sum('order_details.card_total_cents'),
            'returns_late' => $this->inbox->returns('to_inspect', $period->contractId, $staff)->where('order_returns.created_at', '<', now()->subDays(self::RETURN_TARGET_DAYS))->count(),
            'low_stock' => $this->lowStock(),
            'no_admin' => $this->withoutMainAdmin($period, $staff),
        ];
    }

    /**
     * Tracked variants (the portal counts them; the warehouse holds the rest) below the low-stock line (shared by every contract), with the first product's name and sizes.
     *
     * @return array{count: int, note: string}
     */
    private function lowStock(): array
    {
        $low = ProductVariant::query()->with('values')->where('purchasable', ProductVariant::TRACKED)->where('stock', '<', ProductScreen::LOW_STOCK_BELOW)->orderBy('product_id')->orderBy('id');
        $count = (clone $low)->count();

        if ($count === 0) {
            return ['count' => 0, 'note' => 'Nothing is running low'];
        }

        $first = (clone $low)->limit(50)->get();
        $product = Product::query()->find($first->first()?->product_id);
        $sizes = [];

        foreach ($first->where('product_id', $product?->getKey()) as $variant) {
            $names = [];

            foreach ($variant->values as $value) {
                if ($value instanceof ProductOptionValue) {
                    $names[] = (string) $value->translate('name');
                }
            }

            if ($names !== []) {
                $sizes[] = implode(' ', $names);
            }
        }

        $more = count($sizes) > 2 || $first->pluck('product_id')->unique()->count() > 1;

        return ['count' => $count, 'note' => trim((string) $product?->translateAttribute('name').' '.implode(', ', array_slice($sizes, 0, 2)).($more ? '…' : ''))];
    }

    /**
     * Live, ending and draft contracts the person may see that have no active main admin.
     *
     * @return array{count: int, note: string}
     */
    private function withoutMainAdmin(DashboardPeriod $period, ?Staff $staff): array
    {
        $contracts = StaffContracts::query($staff)->whereIn('status', [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended, ContractStatus::Draft])
            ->when($period->contractId !== null, fn ($q) => $q->whereKey($period->contractId))->orderBy('name')->get(['id', 'name']);
        $covered = $this->inbox->contractsWithMainAdmin($contracts->modelKeys());
        $missing = $contracts->reject(fn ($contract): bool => $covered->has($contract->id));

        return ['count' => $missing->count(), 'note' => $missing->isEmpty() ? 'Every contract has one' : $missing->take(2)->pluck('name')->implode(', ').($missing->count() > 2 ? '…' : '')];
    }

    /**
     * Net sales ex GST, orders and average order value for the range, with the change against the range before
     * it, and what customers still owe (not tied to the range). `sales.gross_cents` is the spend report's own
     * total (GST included) for the same range.
     *
     * The `previous` values are the same figures for the range before, for the "vs …" line.
     *
     * @return array{sales: array{cents: int, gross_cents: int, change: float|null, previous_cents: int}, orders: array{count: int, change: float|null, previous: int}, average: array{cents: int, change: float|null, previous_cents: int}, receivables: array{cents: int, count: int}, returns: array{rate: float, previous: float, change: float|null}}
     */
    public function kpis(DashboardPeriod $period, ?Staff $staff = null): array
    {
        $now = $this->spend($period, $staff);
        $before = $this->spend($period->previous(), $staff);
        $invoices = $this->inbox->invoices('issued', $period->contractId, $staff);
        $owed = array_filter($this->inbox->balances($invoices), fn (int $cents): bool => $cents > 0);

        return [
            'sales' => ['cents' => $now['ex_gst'], 'gross_cents' => $now['gross'], 'change' => self::change($now['ex_gst'], $before['ex_gst']), 'previous_cents' => $before['ex_gst']],
            'orders' => ['count' => $now['orders'], 'change' => self::change($now['orders'], $before['orders']), 'previous' => $before['orders']],
            'average' => ['cents' => $now['average'], 'change' => self::change($now['average'], $before['average']), 'previous_cents' => $before['average']],
            'receivables' => ['cents' => array_sum($owed), 'count' => count($owed)],
            'returns' => $this->returnsRate($period, $now['orders'], $before['orders'], $staff),
        ];
    }

    /**
     * Returns raised in the range as a share of the orders placed in it, and the same for the range before. The
     * change is in percentage points (Figma "0.4 pts"); a fall is good.
     *
     * @return array{rate: float, previous: float, change: float|null}
     */
    private function returnsRate(DashboardPeriod $period, int $orders, int $ordersBefore, ?Staff $staff): array
    {
        $count = fn (DashboardPeriod $range): int => $this->inbox->returns('all', $range->contractId, $staff)
            ->whereBetween('order_returns.created_at', [$range->startUtc(), $range->endUtc()])->count();
        $rate = fn (int $returns, int $placed): float => $placed === 0 ? 0.0 : round($returns / $placed * 100, 1);
        $now = $rate($count($period), $orders);
        $before = $rate($count($period->previous()), $ordersBefore);

        return ['rate' => $now, 'previous' => $before, 'change' => $ordersBefore === 0 ? null : round($now - $before, 1)];
    }

    /**
     * Orders and spend for each contract in the range (the spend report's rule, GST included), biggest first.
     *
     * @return array<int, array{orders: int, cents: int}> contract id => totals
     */
    public function contractTotals(DashboardPeriod $period, ?Staff $staff = null): array
    {
        $totals = [];

        foreach ($this->reports->spend($staff, $period->contractId, $this->day($period->from), $this->day($period->until)) as $row) {
            $id = (int) ($row['contract_id'] ?? 0);
            $totals[$id] ??= ['orders' => 0, 'cents' => 0];
            $totals[$id]['orders'] += $row['orders'];
            $totals[$id]['cents'] += $row['employer_cents'] + $row['card_cents'];
        }

        uasort($totals, fn (array $a, array $b): int => [$b['orders'], $b['cents']] <=> [$a['orders'], $a['cents']]);

        return $totals;
    }

    /**
     * Who paid for the range, from the spend report's payer split (GST included), and the card refunds the
     * spend report already took off the staff card figure.
     *
     * @return array{company: int, allowance: int, card: int, refunded: int}
     */
    public function whoPaid(DashboardPeriod $period, ?Staff $staff = null): array
    {
        $spend = $this->spend($period, $staff);

        return ['company' => $spend['company'], 'allowance' => $spend['allowance'], 'card' => $spend['card'], 'refunded' => $spend['refunded']];
    }

    /**
     * Net sales ex GST (whole cents) and orders for each day of the range (each month past about two months), by the
     * spend report's rule, for the sparklines and the sales chart. `dates` are the bucket keys (Y-m-d or Y-m).
     *
     * @return array{dates: list<string>, labels: list<string>, sales: list<int>, orders: list<int>}
     */
    public function trend(DashboardPeriod $period, ?Staff $staff = null): array
    {
        $buckets = $this->buckets($period);
        $gross = array_fill_keys(array_keys($buckets), 0);
        $orders = $gross;

        foreach ($this->reports->spend($staff, $period->contractId, $this->day($period->from), $this->day($period->until), self::bucketFormat($period)) as $row) {
            if (array_key_exists($row['month'], $gross)) {
                $gross[$row['month']] += $row['employer_cents'] + $row['card_cents'];
                $orders[$row['month']] += $row['orders'];
            }
        }

        $gstShare = $this->gstShare($period, $staff);

        return [
            'dates' => array_map(strval(...), array_keys($buckets)),
            'labels' => array_values($buckets),
            'sales' => array_values(array_map(fn (int $cents): int => self::exGst($cents, $gstShare), $gross)),
            'orders' => array_values($orders),
        ];
    }

    /**
     * Net sales ex GST over time, one line for each of the biggest contracts. Days for a range up to about two
     * months, months after that. Values are dollars, for drawing only.
     *
     * @return array{labels: list<string>, datasets: list<array{label: string, data: list<float>}>}
     */
    public function salesByContract(DashboardPeriod $period, ?Staff $staff = null): array
    {
        $labels = $this->buckets($period);
        $gstShare = $this->gstShare($period, $staff);
        /** @var array<int, array<string, int>> $cents contract id => bucket => cents */
        $cents = [];

        foreach ($this->reports->spend($staff, $period->contractId, $this->day($period->from), $this->day($period->until), self::bucketFormat($period)) as $row) {
            $id = (int) ($row['contract_id'] ?? 0);
            $cents[$id][$row['month']] = ($cents[$id][$row['month']] ?? 0) + $row['employer_cents'] + $row['card_cents'];
        }

        $names = StaffContracts::query($staff)->whereKey(array_keys($cents))->pluck('name', 'id');
        uasort($cents, fn (array $a, array $b): int => array_sum($b) <=> array_sum($a));
        $lines = [];

        foreach (array_map(strval(...), array_keys($labels)) as $bucket) {
            $rank = 0;

            foreach ($cents as $contractId => $buckets) {
                $name = $rank++ < self::CHART_CONTRACTS ? (string) ($names[$contractId] ?? 'Contract '.$contractId) : 'Other';
                $lines[$name][$bucket] = ($lines[$name][$bucket] ?? 0) + ($buckets[$bucket] ?? 0);
            }
        }

        $datasets = [];

        foreach ($lines as $name => $values) {
            $datasets[] = ['label' => $name, 'data' => array_map(fn (string $bucket): float => round(self::exGst($values[$bucket] ?? 0, $gstShare) / 100, 2), array_map(strval(...), array_keys($labels)))];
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
     * @return list<array{actor: string, text: string, contract: string|null, when: CarbonImmutable}>
     */
    public function recentActivity(DashboardPeriod $period, ?Staff $staff = null, int $limit = 6): array
    {
        $audits = $this->activity->forStaff($staff)->when($period->contractId !== null, fn ($q) => $q->where('audits.contract_id', $period->contractId))->limit($limit)->get();
        $names = StaffContracts::query($staff)->whereKey($audits->map(fn (Audit $audit): mixed => $audit->getAttribute('contract_id'))->filter()->unique()->all())->pluck('name', 'id');

        $records = $this->inbox->recordNames($audits, $staff);

        return $audits->map(fn (Audit $audit): array => [
            'actor' => ActivityLog::actorName($audit),
            'text' => ActivityLog::actorName($audit).' '.strtolower(ActivityLog::eventLabel($audit)).' '.($records[$audit->auditable_type.'|'.$audit->auditable_id] ?? strtolower(ActivityLog::recordLabel($audit))),
            'contract' => ($id = $audit->getAttribute('contract_id')) === null ? null : ($names[$id] ?? null),
            'when' => CarbonImmutable::parse($audit->created_at),
        ])->all();
    }

    /**
     * Live, ending and draft contracts, soonest ending first, with the work waiting in each and how far set-up is.
     *
     * @return list<array{id: int, name: string, status: ContractStatus, ends_on: CarbonImmutable|null, days_left: int|null, waiting: int, overdue: int, progress: int, orders: int|null, cents: int|null, version: int|null, since: CarbonImmutable|null, has_admin: bool, created_on: CarbonImmutable, payment_failed: bool}>
     */
    public function contractHealth(DashboardPeriod $period, ?Staff $staff = null, int $limit = 5): array
    {
        $contracts = StaffContracts::query($staff)->whereIn('status', [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended, ContractStatus::Draft])
            ->when($period->contractId !== null, fn ($q) => $q->whereKey($period->contractId))
            ->get();
        // The end date is a rule of the live version (G2), not a column.
        $endDates = ContractDates::endDatesFor($contracts);
        $contracts = $contracts->sortBy([fn ($a, $b): int => ($endDates[$a->id] === null) <=> ($endDates[$b->id] === null), fn ($a, $b): int => $endDates[$a->id] <=> $endDates[$b->id], ['name', 'asc']])->take($limit);
        $waiting = $this->inbox->approvals('us', $period->contractId, $staff)->reorder()->setEagerLoads([])->pluck('order_details.contract_id')->countBy();
        $overdue = $this->inbox->invoices('overdue', $period->contractId, $staff)->reorder()->setEagerLoads([])->pluck('invoices.contract_id')->countBy();
        $progress = $this->inbox->setupProgress($contracts->modelKeys(), $staff);
        $today = CarbonImmutable::now(DashboardPeriod::TZ)->startOfDay();
        $totals = $this->contractTotals($period, $staff);
        $versions = $this->inbox->startedVersions($contracts->modelKeys());
        $admins = $this->inbox->contractsWithMainAdmin($contracts->modelKeys());
        $failed = $this->inbox->orders('payment_failed', $period->contractId, $staff)->reorder()->setEagerLoads([])->pluck('order_details.contract_id')->countBy();

        return $contracts->map(fn ($contract): array => [
            'id' => (int) $contract->id,
            'name' => $contract->name,
            'status' => $contract->status,
            'ends_on' => $endDates[$contract->id] === null ? null : CarbonImmutable::parse($endDates[$contract->id], DashboardPeriod::TZ),
            'days_left' => $endDates[$contract->id] === null ? null : (int) $today->diffInDays(CarbonImmutable::parse($endDates[$contract->id], DashboardPeriod::TZ), false),
            'waiting' => (int) ($waiting[$contract->id] ?? 0),
            'overdue' => (int) ($overdue[$contract->id] ?? 0),
            'progress' => $progress[$contract->id] ?? 0,
            'orders' => $contract->status === ContractStatus::Draft ? null : ($totals[$contract->id]['orders'] ?? 0),
            'cents' => $contract->status === ContractStatus::Draft ? null : ($totals[$contract->id]['cents'] ?? 0),
            'version' => ($version = $versions->get($contract->id)) === null ? null : (int) $version->number,
            'since' => $version === null ? null : CarbonImmutable::parse($version->effective_from)->setTimezone(DashboardPeriod::TZ),
            'has_admin' => $admins->has($contract->id),
            'created_on' => CarbonImmutable::parse($contract->created_at)->setTimezone(DashboardPeriod::TZ),
            'payment_failed' => ($failed[$contract->id] ?? 0) > 0,
        ])->all();
    }

    /**
     * The spend report's totals for the range.
     *
     * @return array{gross: int, ex_gst: int, orders: int, average: int, company: int, allowance: int, card: int, refunded: int}
     */
    private function spend(DashboardPeriod $period, ?Staff $staff): array
    {
        $total = ['gross' => 0, 'orders' => 0, 'company' => 0, 'allowance' => 0, 'card' => 0, 'refunded' => 0];

        foreach ($this->reports->spend($staff, $period->contractId, $this->day($period->from), $this->day($period->until)) as $row) {
            $total['gross'] += $row['employer_cents'] + $row['card_cents'];
            $total['orders'] += $row['orders'];
            $total['company'] += $row['company_cents'];
            $total['allowance'] += $row['allowance_cents'];
            $total['card'] += $row['card_cents'];
            $total['refunded'] += $row['refunded_cents'];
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

    /**
     * The chart buckets for the range: each day up to about two months, each month after that.
     *
     * @return array<string, string> bucket key (Y-m-d or Y-m) => label (DD/MM or Mon YYYY)
     */
    private function buckets(DashboardPeriod $period): array
    {
        $daily = self::bucketFormat($period) === 'Y-m-d';
        $labels = [];
        $cursor = $daily ? $period->from : $period->from->startOfMonth();

        while ($cursor->lte($period->until)) {
            $labels[$cursor->format($daily ? 'Y-m-d' : 'Y-m')] = $cursor->format($daily ? 'd/m' : 'M Y');
            $cursor = $daily ? $cursor->addDay() : $cursor->addMonthNoOverflow();
        }

        return $labels;
    }

    private static function bucketFormat(DashboardPeriod $period): string
    {
        return $period->days() <= 62 ? 'Y-m-d' : 'Y-m';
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
