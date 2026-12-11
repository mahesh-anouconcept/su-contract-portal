<?php

namespace App\Reports;

use App\Allowances\Allowances;
use App\Auth\StaffContracts;
use App\Enums\ContractStatus;
use App\Enums\RefundStatus;
use App\Lunar\Models\OrderLine;
use App\Models\AllowanceAccount;
use App\Models\AllowanceEntry;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\RefundRequest;
use App\Models\Scopes\ContractScope;
use App\Orders\SpendReport;
use App\Orders\StaffOrderReader;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Lunar\Admin\Models\Staff;

/**
 * The one place that reads money, refunds and counts across contracts for staff reports (Task 11B).
 * It lifts the contract scope by name, then limits every query to the contracts the staff member may
 * see (StaffContracts): a limited person never gets another contract's row, and one with no contracts
 * gets none. A contract id the person asks for narrows the list after that limit, so it can never
 * widen it. It is on the contract-scope architecture test's allow-list.
 *
 * The spend rule is SpendReport::rowsFrom, shared with the client report. It never lifts a scope, so
 * this class limits the orders, saved payer lines, repayments and allowance reversals. The
 * allowance use report is worked out inside each contract in turn (ContractContext::run).
 * Nothing here writes.
 *
 * @phpstan-import-type Row from SpendReport
 */
final class StaffReportReader
{
    public function __construct(private readonly StaffOrderReader $people, private readonly ContractContext $context) {}

    /**
     * Spend by contract, branch and month for the contracts the person may see.
     *
     * @return list<Row>
     */
    public function spend(?Staff $staff, mixed $contractId, ?Carbon $from = null, ?Carbon $until = null, string $bucket = 'Y-m'): array
    {
        $lift = fn ($relation) => $relation->withoutGlobalScope(ContractScope::class);
        $orders = $this->limit(OrderDetail::query()->withoutGlobalScope(ContractScope::class)->with(['wearer' => $lift, 'wearer.account' => $lift]), $staff, 'contract_id', $contractId);
        $refunds = $this->limit(RefundRequest::query()->withoutGlobalScope(ContractScope::class), $staff, 'contract_id', $contractId);
        $lines = $this->limit(OrderLine::query()->withoutGlobalScope(ContractScope::class), $staff, 'contract_id', $contractId);
        $allowanceEntries = $this->limit(AllowanceEntry::query()->withoutGlobalScope(ContractScope::class), $staff, 'contract_id', $contractId);

        return SpendReport::rowsFrom($orders, $refunds, $from, $until, byContract: true, lines: $lines, allowanceEntries: $allowanceEntries, bucket: $bucket);
    }

    /**
     * Card refunds in the contracts the person may see, newest first.
     *
     * @return Builder<RefundRequest>
     */
    public function refunds(?Staff $staff, mixed $contractId, ?Carbon $from = null, ?Carbon $until = null): Builder
    {
        $query = $this->limit(RefundRequest::query()->withoutGlobalScope(ContractScope::class)->with('contract'), $staff, 'refund_requests.contract_id', $contractId);

        return $query
            ->when($from !== null, fn (Builder $q) => $q->where('refund_requests.created_at', '>=', self::dayStart($from)))
            ->when($until !== null, fn (Builder $q) => $q->where('refund_requests.created_at', '<=', self::dayEnd($until)));
    }

    /**
     * People in the contracts the person may see.
     *
     * @return Builder<Membership>
     */
    public function people(?Staff $staff, mixed $contractId): Builder
    {
        $query = $this->people->memberships($staff);

        return is_numeric($contractId) ? $query->where('contract_user.contract_id', (int) $contractId) : $query;
    }

    /**
     * Allowance use per contract and group: people, units left, reserved and used. Each contract is
     * read inside its own context, so the ledger's scope is never lifted.
     *
     * @return list<array{contract_id: int, contract: string, group: string, people: int, available: int, reserved: int, used: int}>
     */
    public function allowanceUse(?Staff $staff, mixed $contractId): array
    {
        $rows = [];
        $contracts = StaffContracts::query($staff ?? StaffContracts::signedIn())->where('status', '!=', ContractStatus::Archived)
            ->when(is_numeric($contractId), fn (Builder $q) => $q->whereKey((int) $contractId))->orderBy('name')->orderBy('id')->get();

        foreach ($contracts as $contract) {
            $this->context->run($contract, function () use ($contract, &$rows): void {
                $accounts = AllowanceAccount::query()->with('group')
                    ->whereHas('membership', fn (Builder $member) => $member->whereNull('deactivated_at'))->orderBy('id')->get();
                $balances = app(Allowances::class)->balances($accounts->modelKeys());
                $groups = [];

                foreach ($accounts as $account) {
                    $name = $account->group->name;
                    $groups[$name] ??= ['contract_id' => (int) $contract->id, 'contract' => $contract->name, 'group' => $name, 'people' => 0, 'available' => 0, 'reserved' => 0, 'used' => 0];
                    $groups[$name]['people']++;
                    $groups[$name]['available'] += $balances[$account->getKey()]->available;
                    $groups[$name]['reserved'] += $balances[$account->getKey()]->reserved;
                    $groups[$name]['used'] += $balances[$account->getKey()]->used;
                }

                ksort($groups);
                array_push($rows, ...array_values($groups));
            });
        }

        return $rows;
    }

    /** Refunds Stripe failed that nobody has repaid another way yet. */
    public function failedRefundsNotRepaid(?Staff $staff, mixed $contractId = null): int
    {
        return $this->limit(RefundRequest::query()->withoutGlobalScope(ContractScope::class), $staff, 'contract_id', $contractId)
            ->where('status', RefundStatus::Failed->value)->whereNull('alternative_refund_recorded_at')->count();
    }

    /**
     * Limits a lifted query to the person's contracts, then to the one they asked for.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function limit(Builder $query, ?Staff $staff, string $column, mixed $contractId): Builder
    {
        $ids = StaffContracts::ids($staff ?? StaffContracts::signedIn());

        if ($ids !== null) {
            $query->whereIn($column, $ids);
        }

        return is_numeric($contractId) ? $query->where($column, (int) $contractId) : $query;
    }

    private static function dayStart(Carbon $day): Carbon
    {
        return $day->copy()->shiftTimezone('Australia/Sydney')->startOfDay()->utc();
    }

    private static function dayEnd(Carbon $day): Carbon
    {
        return $day->copy()->shiftTimezone('Australia/Sydney')->endOfDay()->utc();
    }
}
