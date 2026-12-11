<?php

use App\Allowances\AllowanceRules;
use App\Auth\ClientAccess;
use Illuminate\Support\Facades\DB;

/*
 * B4a review fix: FOR NO KEY UPDATE is only right where the locked row is later updated in place. Where the
 * same row is deleted, or a unique column changes, the lock must already be FOR UPDATE, so it is never
 * strengthened half way through the transaction (which is the deadlock the lighter lock removed).
 */

/** The row locks a piece of work takes: table, then the lock wording. */
function locksTakenBy(Closure $work): array
{
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (preg_match('/for (no key )?update$/', $query->sql, $wording) === 1 && preg_match('/from "(\w+)"/', $query->sql, $table) === 1) {
            $locks[$table[1]][] = trim($wording[0]);
        }
    });
    $work();

    return $locks;
}

it('takes FOR UPDATE on the group that deleteGroup deletes, and the lighter lock nowhere it is not needed', function () {
    $w = clientWorld();
    $staff = signedIn(staffWith(['Update:Contract']));
    $group = app(AllowanceRules::class)->saveGroup(null, 'Hats', [], $staff);

    $locks = locksTakenBy(fn () => app(AllowanceRules::class)->deleteGroup($group, $staff));

    expect($locks['allowance_groups'])->toContain('for update')->not->toContain('for no key update');
});

it('takes FOR UPDATE on the role that deleteRole deletes', function () {
    $w = clientWorld();
    actAs($w['owner']);
    $role = app(ClientAccess::class)->saveRole(null, 'Spare', 30, [], $w['owner']);

    $locks = locksTakenBy(fn () => app(ClientAccess::class)->deleteRole($role, $w['owner']));

    // The role is soft deleted, so a later re-lock inside delete() may be the lighter one: the first lock decides.
    expect($locks['client_roles'][0])->toBe('for update');
});
