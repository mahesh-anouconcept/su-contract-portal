<?php

namespace App\Reports;

use App\Allowances\Allowances;
use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Enums\OrderState;
use App\Filament\Client\Pages\OrderApprovalsInbox;
use App\Models\AllowanceAccount;
use App\Models\AllowanceGroup;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\OrderSummary;
use App\Orders\OrderViews;
use App\Orders\SpendReport;
use Illuminate\Support\Carbon;

/**
 * The client overview's figures (Task 11B), for one signed-in member, inside their contract (the
 * ordinary scope). Everybody active sees their own open orders and their own allowance. The rest
 * depends on what their role holds: approvals waiting (`orders.approve`), spend this year
 * (`reports.view`) and their team's allowance (`allowances.view`). Each of those reads only the
 * people the member may see (see down, never sideways), through OrderViews and ClientAccess.
 */
final class ClientFigures
{
    public function __construct(
        private readonly ClientAccess $access,
        private readonly OrderViews $views,
        private readonly SpendReport $spend,
        private readonly Allowances $allowances,
    ) {}

    /**
     * @return array{tiles: list<array{0: string, 1: string}>, sections: list<array<string, mixed>>}
     */
    public function for(?Membership $me): array
    {
        if ($me === null || ! $me->isActive()) {
            return ['tiles' => [], 'sections' => []];
        }

        $tiles = [];
        $sections = [];

        // Only the main admin decides the client step, so only the main admin has orders waiting for them.
        if ($me->is_main_admin && $this->access->can($me, ClientPermissions::APPROVE_ORDERS)) {
            $tiles[] = ['Orders waiting for your approval', (string) (int) OrderApprovalsInbox::getNavigationBadge()];
        }

        if ($this->access->can($me, ClientPermissions::VIEW_REPORTS)) {
            $today = now('Australia/Sydney');
            $rows = $this->spend->rows($me, Carbon::parse($today->copy()->startOfYear()->toDateString()), Carbon::parse($today->toDateString()));
            $tiles[] = ['Employer paid this year', OrderSummary::dollars((int) array_sum(array_column($rows, 'employer_cents')))];
            $tiles[] = ['Paid by card this year', OrderSummary::dollars((int) array_sum(array_column($rows, 'card_cents')))];
        }

        if ($this->access->can($me, ClientPermissions::VIEW_ALLOWANCES)) {
            $team = $this->teamAllowance($me);
            $tiles[] = ['People in your team with an allowance', (string) $team['people']];
            $tiles[] = ['Team allowance units left', (string) $team['available']];
        }

        $open = $this->openOrders($me);
        $tiles[] = ['Your open orders', (string) count($open)];
        $sections[] = ['title' => 'Your open orders', 'heads' => ['Order', 'Status', 'Employer pays', 'Card pays'], 'lines' => $open, 'empty' => 'You have no open orders.'];
        $sections[] = ['title' => 'Your allowance', 'heads' => ['Item', 'Left', 'On order', 'Used'], 'lines' => $this->ownAllowance($me), 'empty' => 'You don’t have an allowance yet.'];

        return ['tiles' => $tiles, 'sections' => $sections];
    }

    /** @return list<list<string>> the person's own orders that have not ended or been delivered, newest first (at most 10) */
    private function openOrders(Membership $me): array
    {
        $open = array_values(array_filter(OrderState::cases(), fn (OrderState $state): bool => $state !== OrderState::Draft && $state->allowedNext() !== []));

        return $this->views->mine($me)->whereIn('state', $open)->orderByDesc('order_id')->limit(10)->get()
            ->map(fn (OrderDetail $order): array => ['#'.$order->order_id, $order->state->label(), OrderSummary::dollars($order->employer_total_cents), OrderSummary::dollars($order->card_total_cents)])->all();
    }

    /** @return list<list<string>> */
    private function ownAllowance(Membership $me): array
    {
        $accounts = AllowanceAccount::query()->with('group')->where('membership_id', $me->getKey())->orderBy('allowance_group_id')->get();
        $balances = $this->allowances->balances($accounts->modelKeys());

        return $accounts->map(fn (AllowanceAccount $account): array => [
            $account->group->name,
            $account->group->show($balances[$account->getKey()]->available),
            $account->group->show($balances[$account->getKey()]->reserved),
            $account->group->show($balances[$account->getKey()]->used),
        ])->all();
    }

    /** @return array{people: int, available: int} the people below the viewer who hold an allowance, and the units they have left */
    private function teamAllowance(Membership $me): array
    {
        $ids = $this->access->visibleTo($me)->pluck('id')->all();
        // Units of items only: a money limit is in dollars and is not added to them.
        $accounts = AllowanceAccount::query()->whereIn('membership_id', $ids)->whereHas('group', fn ($group) => $group->where('unit', AllowanceGroup::ITEMS))
            ->whereHas('membership', fn ($member) => $member->whereNull('deactivated_at'))->get();
        $balances = $this->allowances->balances($accounts->modelKeys());

        return [
            'people' => $accounts->pluck('membership_id')->unique()->count(),
            'available' => array_sum(array_map(fn ($balance): int => $balance->available, $balances)),
        ];
    }
}
