<?php

namespace App\Reports;

use App\Auth\StaffContracts;
use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Enums\RefundStatus;
use App\Invoicing\InvoiceStatus;
use App\Lunar\Models\OrderLine;
use App\Lunar\Models\ProductVariant;
use App\Models\Account;
use App\Models\AllowanceAdjustmentRequest;
use App\Models\Audit;
use App\Models\ContractVersion;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Membership;
use App\Models\OrderApproval;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\RefundRequest;
use App\Models\Scopes\ContractScope;
use App\Orders\SpendReport;
use App\Orders\StaffOrderReader;
use App\Returns\StaffReturnReader;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Lunar\Admin\Models\Staff;

/**
 * The one place that builds the staff inboxes (orders, approvals, returns, invoices, allowance requests)
 * across contracts, and the one query each dashboard tile counts. A tile and the list it opens ask the
 * same method for the same tab, so the number and the rows always agree.
 *
 * Orders and returns come from their own staff readers, which already lift the contract scope and limit
 * the query to the contracts the person may see. Invoices and allowance requests are lifted and limited
 * here in the same way (StaffContracts), and an optional contract narrows the query after that limit, so
 * it can never widen it. Related records are loaded by name with the scope lifted. It is on the
 * contract-scope architecture test's allow-list. Nothing here writes.
 */
final class StaffInboxReader
{
    /** @var array<string, string> */
    public const ORDER_TABS = [
        'all' => 'All',
        'awaiting_approval' => 'Awaiting approval',
        'to_ship' => 'To ship',
        'payment_failed' => 'Payment failed',
        'returns' => 'Returns',
        'refund_failed' => 'Refund failed',
        'cancelled' => 'Cancelled',
    ];

    /** @var array<string, string> */
    public const APPROVAL_TABS = ['us' => 'Waiting for us', 'client' => 'Waiting for client approvers'];

    /** @var array<string, string> */
    public const RETURN_TABS = ['all' => 'All', 'to_decide' => 'To decide', 'to_inspect' => 'To inspect', 'to_finish' => 'To finish', 'done' => 'Done'];

    /** @var array<string, string> */
    public const INVOICE_TABS = ['all' => 'All', 'draft' => 'Draft', 'issued' => 'Issued', 'overdue' => 'Overdue', 'paid' => 'Paid', 'notes' => 'Adjustment notes'];

    /** @var array<string, string> */
    public const REQUEST_TABS = ['pending' => 'Waiting', 'all' => 'All'];

    /** Days Southern Uniforms aims to finish a return in. */
    public const RETURN_TARGET_DAYS = 5;

    public function __construct(private readonly StaffOrderReader $orders, private readonly StaffReturnReader $returns) {}

    /**
     * @return Builder<OrderDetail>
     */
    public function orders(string $tab, mixed $contractId = null, ?Staff $staff = null): Builder
    {
        $query = $this->orders->orders($staff);

        match ($tab) {
            'awaiting_approval' => $query->where('order_details.state', OrderState::AwaitingApproval->value),
            'to_ship' => $query->whereIn('order_details.state', [OrderState::Approved->value, OrderState::SentToShipstation->value, OrderState::PartiallyShipped->value]),
            'payment_failed' => $query->where('order_details.state', OrderState::PaymentExpired->value),
            'cancelled' => $query->where('order_details.state', OrderState::Cancelled->value),
            'returns' => $query->whereExists(OrderReturn::query()->withoutGlobalScope(ContractScope::class)
                ->whereColumn('order_returns.order_id', 'order_details.order_id')
                ->whereColumn('order_returns.contract_id', 'order_details.contract_id')
                ->whereIn('order_returns.status', OrderReturn::OPEN)),
            'refund_failed' => $query->whereExists(RefundRequest::query()->withoutGlobalScope(ContractScope::class)
                ->whereColumn('refund_requests.order_id', 'order_details.order_id')
                ->whereColumn('refund_requests.contract_id', 'order_details.contract_id')
                ->where('refund_requests.status', RefundStatus::Failed->value)->whereNull('refund_requests.alternative_refund_recorded_at')),
            default => $query,
        };

        return $this->inContract($query, 'order_details.contract_id', $contractId);
    }

    /**
     * Orders that wait for a decision: 'us' is a pending Southern Uniforms step, 'client' a pending step
     * for the client's own approvers.
     *
     * @return Builder<OrderDetail>
     */
    public function approvals(string $tab, mixed $contractId = null, ?Staff $staff = null): Builder
    {
        $mine = $tab !== 'client';
        $pending = fn (string $column) => OrderApproval::query()->withoutGlobalScope(ContractScope::class)->select($column)
            ->whereColumn('order_approvals.order_id', 'order_details.order_id')
            ->whereColumn('order_approvals.contract_id', 'order_details.contract_id')
            ->where('order_approvals.decision', OrderApproval::PENDING)->orderBy('order_approvals.step')->limit(1);
        $query = $this->orders->orders($staff)->addSelect(['pending_expires_at' => $pending('order_approvals.expires_at'), 'pending_kind' => $pending('order_approvals.kind')])
            ->where('order_details.state', OrderState::AwaitingApproval->value)
            ->whereExists(OrderApproval::query()->withoutGlobalScope(ContractScope::class)
                ->whereColumn('order_approvals.order_id', 'order_details.order_id')
                ->whereColumn('order_approvals.contract_id', 'order_details.contract_id')
                ->where('order_approvals.decision', OrderApproval::PENDING)
                ->where('order_approvals.kind', $mine ? '=' : '!=', OrderApproval::SU));

        return $this->inContract($query, 'order_details.contract_id', $contractId);
    }

    /**
     * @return Builder<OrderReturn>
     */
    public function returns(string $tab, mixed $contractId = null, ?Staff $staff = null): Builder
    {
        $query = $this->returns->returns($staff);

        match ($tab) {
            'to_decide' => $query->where('order_returns.status', OrderReturn::REQUESTED),
            'to_inspect' => $query->where('order_returns.status', OrderReturn::APPROVED),
            'to_finish' => $query->where('order_returns.status', OrderReturn::RECEIVED),
            'done' => $query->whereIn('order_returns.status', [OrderReturn::COMPLETED, OrderReturn::REJECTED]),
            default => $query,
        };

        return $this->inContract($query, 'order_returns.contract_id', $contractId);
    }

    /**
     * Invoices and adjustment notes (never discarded drafts). Overdue and paid are decided by what is still
     * owed, worked out by balances().
     *
     * @return Builder<Invoice>
     */
    public function invoices(string $tab, mixed $contractId = null, ?Staff $staff = null): Builder
    {
        $query = $this->limit(Invoice::query()->withoutGlobalScope(ContractScope::class)->with('contract')->select('invoices.*')
            ->where('invoices.status', '!=', Invoice::DISCARDED), $staff, 'invoices.contract_id');
        $query = $this->inContract($query, 'invoices.contract_id', $contractId);

        return match ($tab) {
            'draft' => $query->where('invoices.kind', Invoice::KIND_INVOICE)->where('invoices.status', Invoice::DRAFT),
            'issued' => $query->where('invoices.kind', Invoice::KIND_INVOICE)->where('invoices.status', Invoice::SENT),
            'notes' => $query->where('invoices.kind', Invoice::KIND_CREDIT_NOTE),
            'overdue' => $query->whereKey($this->overdueIds($query)),
            'paid' => $query->whereKey($this->paidIds($query)),
            default => $query,
        };
    }

    /**
     * What is still owed on each sent invoice in the query, in cents (total, less issued adjustment notes
     * against it, less payments, plus reversals; the same rule as InvoicePayments::balance, read for many).
     *
     * @param  Builder<Invoice>  $invoices
     * @return array<int, int> invoice id => cents
     */
    public function balances(Builder $invoices): array
    {
        $sent = (clone $invoices)->reorder()->where('invoices.kind', Invoice::KIND_INVOICE)->where('invoices.status', Invoice::SENT)->get(['invoices.id', 'invoices.total_cents']);
        $ids = $sent->pluck('id')->all();

        if ($ids === []) {
            return [];
        }

        $owed = $sent->mapWithKeys(fn (Invoice $invoice): array => [$invoice->id => $invoice->total_cents])->all();

        foreach (Invoice::query()->withoutGlobalScope(ContractScope::class)->where('kind', Invoice::KIND_CREDIT_NOTE)->where('status', Invoice::ISSUED)
            ->whereIn('credits_invoice_id', $ids)->get(['credits_invoice_id', 'total_cents']) as $note) {
            $owed[$note->credits_invoice_id] -= $note->total_cents;
        }

        foreach (InvoicePayment::query()->withoutGlobalScope(ContractScope::class)->whereIn('invoice_id', $ids)->get(['invoice_id', 'kind', 'amount_cents']) as $payment) {
            $owed[$payment->invoice_id] -= $payment->kind === InvoicePayment::PAYMENT ? $payment->amount_cents : -$payment->amount_cents;
        }

        return $owed;
    }

    /**
     * Ageing of what is owed on sent invoices: not yet due, then days past the due date.
     *
     * @return array<string, array{label: string, cents: int, count: int}>
     */
    public function ageing(mixed $contractId = null, ?Staff $staff = null): array
    {
        $buckets = [
            'current' => ['label' => 'Current', 'cents' => 0, 'count' => 0],
            '1_30' => ['label' => '1 to 30 days', 'cents' => 0, 'count' => 0],
            '31_60' => ['label' => '31 to 60 days', 'cents' => 0, 'count' => 0],
            '61_90' => ['label' => '61 to 90 days', 'cents' => 0, 'count' => 0],
            '90_plus' => ['label' => 'Over 90 days', 'cents' => 0, 'count' => 0],
        ];
        $query = $this->invoices('issued', $contractId, $staff);
        $today = InvoiceStatus::today();
        $owed = $this->balances($query);

        foreach ($query->get(['invoices.id', 'invoices.due_on']) as $invoice) {
            $cents = $owed[$invoice->id] ?? 0;

            if ($cents < 1) {
                continue;
            }

            $late = $invoice->due_on === null ? 0 : (int) $invoice->due_on->startOfDay()->diffInDays($today, false);
            $key = match (true) {
                $late < 1 => 'current',
                $late <= 30 => '1_30',
                $late <= 60 => '31_60',
                $late <= 90 => '61_90',
                default => '90_plus',
            };
            $buckets[$key]['cents'] += $cents;
            $buckets[$key]['count']++;
        }

        return $buckets;
    }

    /**
     * @return Builder<AllowanceAdjustmentRequest>
     */
    public function allowanceRequests(string $tab, mixed $contractId = null, ?Staff $staff = null): Builder
    {
        $lift = fn ($relation) => $relation->withoutGlobalScope(ContractScope::class);
        $query = $this->limit(AllowanceAdjustmentRequest::query()->withoutGlobalScope(ContractScope::class)->select('allowance_adjustment_requests.*')
            ->with(['contract', 'membership' => $lift, 'membership.user', 'requestedBy' => $lift, 'requestedBy.user', 'group' => $lift]), $staff, 'allowance_adjustment_requests.contract_id');

        if ($tab === 'pending') {
            $query->where('allowance_adjustment_requests.status', AllowanceAdjustmentRequest::PENDING);
        }

        return $this->inContract($query, 'allowance_adjustment_requests.contract_id', $contractId);
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return list<int>
     */
    private function overdueIds(Builder $query): array
    {
        $today = InvoiceStatus::today()->toDateString();
        $owed = $this->balances($query);
        $due = (clone $query)->reorder()->whereIn('invoices.id', array_keys($owed))->whereDate('invoices.due_on', '<', $today)->pluck('invoices.id')->all();

        return array_values(array_filter($due, fn (int $id): bool => ($owed[$id] ?? 0) > 0));
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return list<int>
     */
    private function paidIds(Builder $query): array
    {
        return array_keys(array_filter($this->balances($query), fn (int $cents): bool => $cents < 1));
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function limit(Builder $query, ?Staff $staff, string $column): Builder
    {
        $ids = StaffContracts::ids($staff ?? StaffContracts::signedIn());

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }

    /**
     * A contract the person chose narrows the query after the limit above. A value that is not a whole
     * number is ignored.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function inContract(Builder $query, string $column, mixed $contractId): Builder
    {
        return is_numeric($contractId) ? $query->where($column, (int) $contractId) : $query;
    }

    /**
     * Product units on counted orders (SpendReport::COUNTED) placed in the range, biggest first. Units are what was
     * ordered less what was cancelled or returned. Only product lines count.
     *
     * @return list<array{name: string, option: string|null, units: int}>
     */
    public function topProducts(DashboardPeriod $period, ?Staff $staff = null, int $limit = 5): array
    {
        $orderIds = $this->orders->orders($staff)->setEagerLoads([])->reorder()
            ->whereIn('order_details.state', array_map(fn (OrderState $state): string => $state->value, SpendReport::COUNTED))
            ->whereBetween('order_details.created_at', [$period->startUtc(), $period->endUtc()])
            ->when($period->contractId !== null, fn (Builder $q) => $q->where('order_details.contract_id', $period->contractId))
            ->select('order_details.order_id');
        $totals = [];

        $lines = $this->limit(OrderLine::query()->withoutGlobalScope(ContractScope::class)->where('line_type', 'product')->whereIn('order_id', $orderIds), $staff, 'contract_id');

        foreach ($lines->get(['description', 'option', 'quantity', 'cancelled', 'returned']) as $line) {
            $key = $line->description.'|'.$line->option;
            $totals[$key] ??= ['name' => (string) $line->description, 'option' => $line->option === null ? null : (string) $line->option, 'units' => 0];
            $totals[$key]['units'] += max(0, $line->quantity - $line->cancelled - $line->returned);
        }

        usort($totals, fn (array $a, array $b): int => [$b['units'], $a['name']] <=> [$a['units'], $b['name']]);

        return array_slice($totals, 0, $limit);
    }

    /**
     * How far each contract's set-up is, as a whole percent: a published version, an account, an active person and a
     * live or ending status are a quarter each.
     *
     * @param  list<int>  $contractIds  ids already limited to the contracts the person may see
     * @return array<int, int> contract id => percent
     */
    public function setupProgress(array $contractIds, ?Staff $staff = null): array
    {
        $has = fn (string $model) => $model::query()->withoutGlobalScope(ContractScope::class)->whereIn('contract_id', $contractIds)->pluck('contract_id')->unique()->flip();
        $versions = $has(ContractVersion::class);
        $accounts = $has(Account::class);
        $people = Membership::query()->withoutGlobalScope(ContractScope::class)->whereIn('contract_id', $contractIds)->whereNull('deactivated_at')->pluck('contract_id')->unique()->flip();
        $progress = [];

        foreach (StaffContracts::query($staff)->whereKey($contractIds)->get(['id', 'status']) as $contract) {
            $progress[(int) $contract->id] = 25 * (int) $versions->has($contract->id) + 25 * (int) $accounts->has($contract->id)
                + 25 * (int) $people->has($contract->id) + 25 * (int) in_array($contract->status, [ContractStatus::Live, ContractStatus::Ending], true);
        }

        return $progress;
    }

    /**
     * The contracts (of those given) that have an active main admin, as a lookup keyed by contract id.
     *
     * @param  list<int>  $contractIds  already limited to what the person may see
     * @return Collection<int, int>
     */
    public function contractsWithMainAdmin(array $contractIds): Collection
    {
        return Membership::query()->withoutGlobalScope(ContractScope::class)->whereIn('contract_id', $contractIds)
            ->where('is_main_admin', true)->whereNull('deactivated_at')->pluck('contract_id')->unique()->flip();
    }

    /**
     * The live version of each contract given (ContractVersion::liveAt, the same rule ContractVersions::live uses).
     *
     * @param  list<int>  $contractIds  already limited to what the person may see
     * @return Collection<int, ContractVersion> keyed by contract id
     */
    public function liveVersions(array $contractIds, ?DateTimeInterface $at = null): Collection
    {
        return ContractVersion::query()->withoutGlobalScope(ContractScope::class)->whereIn('contract_id', $contractIds)
            ->liveAt($at)->get()->unique('contract_id')->keyBy('contract_id');
    }

    /**
     * The newest version that has started, for each of the contracts given.
     *
     * @param  list<int>  $contractIds  already limited to what the person may see
     * @return Collection<int, ContractVersion> keyed by contract id
     */
    public function startedVersions(array $contractIds): Collection
    {
        return ContractVersion::query()->withoutGlobalScope(ContractScope::class)->whereIn('contract_id', $contractIds)
            ->where('effective_from', '<=', now())->orderBy('number')->get(['contract_id', 'number', 'effective_from'])->keyBy('contract_id');
    }

    /**
     * Plain names for the records audit rows are about, for sentences on the dashboard: a product variant by its SKU
     * and an order by its number. Only those two fields are read (never changed values), inside the person's contracts.
     * Records of other kinds are not named here.
     *
     * @param  Collection<int, Audit>  $audits
     * @return array<string, string> "audited type|id" => words, for example "product variant DEMO-POLO-S"
     */
    public function recordNames(Collection $audits, ?Staff $staff = null): array
    {
        $names = [];
        $ids = fn (string $class) => $audits->where('auditable_type', (new $class)->getMorphClass())->pluck('auditable_id')->unique()->all();

        // Variants carry no contract of their own: the ids come only from audit rows already limited to the person's contracts.
        foreach (ProductVariant::query()->withoutGlobalScope(ContractScope::class)->whereKey($ids(ProductVariant::class))->get(['id', 'sku']) as $variant) {
            $names[(new ProductVariant)->getMorphClass().'|'.$variant->id] = 'product variant '.$variant->sku;
        }

        foreach ($this->limit(OrderDetail::query()->withoutGlobalScope(ContractScope::class)->whereKey($ids(OrderDetail::class)), $staff, 'contract_id')->get(['id', 'order_id']) as $order) {
            $names[(new OrderDetail)->getMorphClass().'|'.$order->id] = 'order #'.$order->order_id;
        }

        return $names;
    }
}
