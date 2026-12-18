<?php

namespace App\Allowances;

use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;

/**
 * Is "the company pays up to a limit" backed by a real limit? One answer for the go-live checklist, the publisher and the approver question:
 * the allowance rules give people something to spend (a count above 0, or a money amount). It never depends on a period being set: an
 * allowance may never reset. A contract with a money limit must also give that limit an amount (a money limit with nothing in it would
 * stop every order, so it is not "set").
 */
final class AllowanceLimits
{
    public static function isSet(): bool
    {
        $positive = AllowanceRule::query()->where(fn ($rule) => $rule->where('quantity', '>', 0)->orWhere('amount_cents', '>', 0))->exists();

        if (! $positive) {
            return false;
        }

        $money = AllowanceGroup::query()->where('unit', AllowanceGroup::MONEY)->value('id');

        return $money === null || AllowanceRule::query()->where('allowance_group_id', $money)->where('amount_cents', '>', 0)->exists();
    }
}
