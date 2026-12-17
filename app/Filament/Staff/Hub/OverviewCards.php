<?php

namespace App\Filament\Staff\Hub;

use App\Allowances\AllowanceTerms;
use App\ContractEngine\Blocks\InvoiceScheduleBlock;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Enums\DeliveryDestination;
use App\Invoicing\Billables;
use App\Invoicing\DueOrder;
use App\Lunar\Models\OrderLine;
use App\Models\ContractVersion;
use App\Models\Invoice;
use App\Models\OrderDetail;
use App\Orders\OrderSummary;
use App\Reports\DashboardPeriod;
use App\Reports\StaffInboxReader;
use App\Reports\StaffReportReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Lunar\Admin\Models\Staff;

/**
 * The numbers and sentences on the contract hub's Overview cards (Figma 16:3), for the contract the
 * request is working in. Every figure reads through the staff readers (StaffReportReader,
 * StaffInboxReader), limited to the signed-in person's contracts and to this one contract, so a card
 * counts the same query as the page it opens. The caller checks the permission for each card first.
 * Rules are read from the live version's frozen snapshot, never from the editable draft. Money is
 * whole cents; nothing here writes.
 */
final class OverviewCards
{
    private const ZONE = TimeWindows::ZONE;

    public function __construct(
        private readonly StaffReportReader $reports,
        private readonly StaffInboxReader $inbox,
        private readonly ContractVersions $versions,
    ) {}

    /**
     * Spend (card plus employer, net of refunds, GST included) and orders over the last 30 days, with the 30 days before.
     *
     * @return array{spend: array{cents: int, previous: int, change: float|null}, orders: array{count: int, previous: int, change: float|null}}
     */
    public function thirtyDays(int $contractId, ?Staff $staff): array
    {
        $now = DashboardPeriod::from('30d', null, null, $contractId);
        $before = $now->previous();
        $current = $this->spendOf($now, $contractId, $staff);
        $earlier = $this->spendOf($before, $contractId, $staff);

        return [
            'spend' => ['cents' => $current['cents'], 'previous' => $earlier['cents'], 'change' => self::change($current['cents'], $earlier['cents'])],
            'orders' => ['count' => $current['orders'], 'previous' => $earlier['orders'], 'change' => self::change($current['orders'], $earlier['orders'])],
        ];
    }

    /**
     * What has been used of the allowance, in units, or null when the live version has no allowance block (or nobody holds one).
     *
     * @return array{percent: int, used: int, total: int}|null
     */
    public function allowance(int $contractId, ?Staff $staff): ?array
    {
        if ($this->block(AllowanceTerms::BLOCK) === null) {
            return null;
        }

        $used = 0;
        $total = 0;

        foreach ($this->reports->allowanceUse($staff, $contractId) as $row) {
            $used += $row['used'];
            $total += $row['available'] + $row['reserved'] + $row['used'];
        }

        return $total <= 0 ? null : ['percent' => min(100, intdiv($used * 100, $total)), 'used' => $used, 'total' => $total];
    }

    /**
     * What customers still owe on sent invoices: cents, how many invoices, and the earliest due date (d/m/Y).
     *
     * @return array{cents: int, count: int, due: string|null}
     */
    public function owed(int $contractId, ?Staff $staff): array
    {
        $invoices = $this->inbox->invoices('issued', $contractId, $staff);
        $owed = array_filter($this->inbox->balances($invoices), fn (int $cents): bool => $cents > 0);
        $due = $owed === [] ? null : $this->inbox->invoices('issued', $contractId, $staff)->whereKey(array_keys($owed))->min('invoices.due_on');

        return ['cents' => array_sum($owed), 'count' => count($owed), 'due' => $due === null ? null : Carbon::parse($due)->format('d/m/Y')];
    }

    /**
     * The newest four orders and how many there are.
     *
     * @return array{rows: list<array{ref: string, person: string, account: string, total: string, label: string, color: string}>, count: int}
     */
    public function recentOrders(int $contractId, ?Staff $staff): array
    {
        $query = $this->inbox->orders('all', $contractId, $staff);
        $count = (clone $query)->count();
        $rows = $query->with(['wearer.user', 'wearer.account'])->reorder('order_details.id', 'desc')->limit(4)->get()
            ->map(fn (OrderDetail $order): array => [
                'ref' => '#'.$order->order_id,
                'person' => (string) $order->wearer?->user?->name,
                'account' => (string) $order->wearer?->account?->name,
                'total' => OrderSummary::dollars($order->employer_total_cents + $order->card_total_cents),
                'label' => $order->state->label(),
                'color' => $order->state->color(),
            ])->all();

        return ['rows' => $rows, 'count' => $count];
    }

    /** How many orders wait for an approval, ours or the client's. */
    public function awaitingApproval(int $contractId, ?Staff $staff): int
    {
        return $this->inbox->approvals('us', $contractId, $staff)->count() + $this->inbox->approvals('client', $contractId, $staff)->count();
    }

    /**
     * Plain sentences for the rules of the live version: who pays, allowance, approval, delivery, invoicing.
     *
     * @return list<string>
     */
    public function rules(): array
    {
        $lines = [];
        $pays = $this->block('who_pays');
        $model = $pays['payer_model'] ?? null;

        if ($model !== null) {
            $card = ($pays['card_extras_allowed'] ?? true) === true ? ' Anything over that, people pay by card.' : '';
            $lines[] = match ($model) {
                'allowance' => 'The company pays for uniforms up to each person’s allowance.'.$card,
                'employer' => 'The company pays for every order.',
                'person' => 'People pay for every order by card.',
                default => null,
            };
        }

        $allowance = $this->block(AllowanceTerms::BLOCK);

        if ($allowance !== null && $model !== 'person' && is_int($allowance['period_months'] ?? null)) {
            $when = ($allowance['reset_basis'] ?? null) === AllowanceTerms::FIXED_DATE && is_string($allowance['fixed_reset_date'] ?? null)
                ? 'on '.CarbonImmutable::parse($allowance['fixed_reset_date'])->format('d/m').' each period'
                : 'on each person’s start-date anniversary';
            $lines[] = 'Allowances last '.$allowance['period_months'].' months and reset '.$when.'.';
        }

        $lines[] = match ($this->block('approval')['mode'] ?? null) {
            'none' => 'Orders go straight through, with no approval.',
            'su' => 'Southern Uniforms approves every order.',
            'client_admin' => 'A client admin approves every order.',
            'both' => 'A client admin approves first, then Southern Uniforms.',
            'over_allocation_only' => 'Orders past the allowance need approval from '.(($this->block('approval')['over_allocation_approver'] ?? null) === 'client_admin' ? 'a client admin' : 'Southern Uniforms').'.',
            default => null,
        };

        $places = array_filter(array_map(fn (mixed $value): ?string => is_string($value) ? DeliveryDestination::tryFrom($value)?->label() : null, $this->block('delivery')['destinations'] ?? []));
        $lines[] = $places === [] ? null : 'Orders can go to '.implode('; ', array_map(mb_strtolower(...), $places)).'.';

        $cycle = $this->block('invoice_schedule')['billing_cycle_days'] ?? null;
        $lines[] = is_int($cycle) ? 'The company is invoiced every '.$cycle.' days after delivery.' : null;

        return array_values(array_filter($lines));
    }

    /**
     * The billing facts the live version holds. A row with no data is left out.
     *
     * @return list<array{string, string}>
     */
    public function billing(): array
    {
        $data = $this->block('invoice_schedule');

        if ($data === null) {
            return [];
        }

        $next = is_int($data['billing_cycle_days'] ?? null) ? $this->nextInvoiceOn() : null;

        return array_values(array_filter([
            is_int($data['billing_cycle_days'] ?? null) ? ['Cycle', 'Every '.$data['billing_cycle_days'].' days after delivery'] : null,
            is_int($data['billing_cycle_days'] ?? null) ? ['Next invoice', $next === null ? 'Nothing delivered to bill yet' : $next->format('d/m/Y')] : null,
            ($sendTo = InvoiceScheduleBlock::recipient($data, $this->block('client_details') ?? [])['email']) !== null ? ['Sent to', $sendTo] : null,
            is_int($data['payment_terms_days'] ?? null) ? ['Payment terms', $data['payment_terms_days'].' days'] : null,
        ]));
    }

    /**
     * When the next invoice can go out, by the engine's own rule (Billables, InvoiceGenerator): each delivered order
     * is billable its cycle after delivery, so it is the earliest such day among delivered orders with units still
     * to bill, and today when that day has passed. Null when nothing delivered is left to bill. Sydney dates.
     */
    public function nextInvoiceOn(): ?CarbonImmutable
    {
        $billables = app(Billables::class);
        $due = $billables->delivered()->filter(fn (DueOrder $order): bool => $order->billableFrom() !== null)->keyBy(fn (DueOrder $order): int => (int) $order->order->order_id);

        if ($due->isEmpty()) {
            return null;
        }

        // One read of every delivered order's lines and one ledger read for them all, not a pair per order.
        $lines = OrderLine::query()->whereIn('order_id', $due->keys())->get();
        $ledger = $billables->ledger($lines->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
        $earliest = null;

        foreach ($lines as $line) {
            $have = $ledger[$line->id];
            $from = $due[(int) $line->order_id]->billableFrom();

            if ($from !== null && ($earliest === null || $from->lessThan($earliest)) && $billables->targetUnits($line) - $have['draft'] - $have['sent'] - $have['written_off'] > 0) {
                $earliest = $from;
            }
        }

        if ($earliest === null) {
            return null;
        }

        $today = CarbonImmutable::now(self::ZONE)->startOfDay();

        return $earliest->greaterThan($today) ? $earliest : $today;
    }

    /** The date the live version was published, d/m/Y (Sydney), or null before the first one. */
    public function publishedOn(): ?string
    {
        $live = $this->versions->live();

        return $live?->published_at->timezone(self::ZONE)->format('d/m/Y');
    }

    /** @return array<string, mixed>|null the data of the first block of this type in the live version */
    private function block(string $type): ?array
    {
        $live = $this->versions->live();

        if (! $live instanceof ContractVersion) {
            return null;
        }

        foreach ($live->snapshot['parts'] ?? [] as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === $type) {
                    return $block['data'];
                }
            }
        }

        return null;
    }

    /** @return array{cents: int, orders: int} */
    private function spendOf(DashboardPeriod $period, int $contractId, ?Staff $staff): array
    {
        $cents = 0;
        $orders = 0;

        foreach ($this->reports->spend($staff, $contractId, Carbon::parse($period->from->format('Y-m-d')), Carbon::parse($period->until->format('Y-m-d'))) as $row) {
            $cents += $row['employer_cents'] + $row['card_cents'];
            $orders += $row['orders'];
        }

        return ['cents' => $cents, 'orders' => $orders];
    }

    private static function change(int $now, int $before): ?float
    {
        return $before === 0 ? null : round(($now - $before) / $before * 100, 1);
    }
}
