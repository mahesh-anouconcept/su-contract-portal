<?php

namespace App\Filament\Client\Shell;

use App\Allowances\Allowances;
use App\Models\AllowanceAccount;
use App\Models\Membership;

/**
 * The allowance meter of the portal (Figma 33:38): what the person has left, what they were given
 * and when it resets. Every number comes from Allowances::balances(), the same figures checkout
 * and the ledger use, and counts units because the engine's allowances are units, not dollars.
 */
final class AllowanceMeter
{
    /**
     * @return array{left: int, total: int, used: int, percent: int, label: string, resets: string, groups: string}|null null when the person has no allowance account
     */
    public function for(?Membership $person): ?array
    {
        if ($person === null) {
            return null;
        }

        $accounts = AllowanceAccount::query()->with('group')->where('membership_id', $person->getKey())->get();

        if ($accounts->isEmpty()) {
            return null;
        }

        $balances = app(Allowances::class)->balances($accounts->modelKeys());
        // The meter counts items. A money limit is in dollars, so it is listed beside them, never added to them.
        $items = $accounts->reject(fn (AllowanceAccount $account): bool => $account->group->isMoney());
        $left = (int) $items->sum(fn (AllowanceAccount $account): int => $balances[$account->getKey()]->available);
        $used = (int) $items->sum(fn (AllowanceAccount $account): int => $balances[$account->getKey()]->used + $balances[$account->getKey()]->reserved);
        $total = $left + $used;
        $start = $accounts->min('period_start');
        $end = $accounts->max('period_end');
        $never = $accounts->contains(fn (AllowanceAccount $account): bool => $account->neverResets());
        $years = $never ? '' : ($start->format('Y') === $end->format('Y') ? $start->format('Y') : $start->format('Y').'–'.$end->format('y'));

        return [
            'left' => $left,
            'total' => $total,
            'used' => $used,
            'percent' => $total === 0 ? 0 : (int) round($left / $total * 100),
            'label' => trim("Your allowance {$years}"),
            'resets' => $never ? 'Never resets' : 'Resets on '.$end->format('d/m/Y'),
            'groups' => $accounts->map(fn (AllowanceAccount $account): string => $account->group->name.': '.$account->group->show($balances[$account->getKey()]->available).' left')->implode(' · '),
        ];
    }
}
