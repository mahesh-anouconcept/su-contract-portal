<?php

use App\Allowances\AllowanceRefused;
use App\Allowances\AllowanceRules;
use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions as P;
use App\Auth\Recipients;
use App\Models\Membership;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/*
 * Decision 8 (B4a): attaching a person or an allowance rule to an account takes the contract row,
 * then the account row, so an account deactivated in flight finishes first. And the main admin
 * invite checks, in the service itself, that the staff member may see the contract.
 */

beforeEach(function () {
    $this->a = clientWorld();
    giveAddress($this->a['east'], subAgent: true);
    grantClientPermissions($this->a['branchAdminRole'], [P::ORDER_FOR_OTHERS, P::VIEW_ORDERS]);
    $this->groupA = allowanceGroup('Tops', [contractProduct()], []);
    $this->staff = signedIn(staffWith(['Update:Contract']));
    $this->b = clientWorld(); // the other contract is now current
    $this->accountB = $this->b['east'];
    app(ContractContext::class)->set($this->a['contract']);
    $this->locks = function (Closure $work): array {
        $locks = [];
        DB::listen(function ($query) use (&$locks): void {
            if (preg_match('/for (no key )?update/', $query->sql) === 1 && preg_match('/from "(\w+)"/', $query->sql, $table) === 1) {
                $locks[] = $table[1];
            }
        });
        $work();

        return $locks;
    };
});

describe('recipients', function () {
    it('locks the contract, then the account, before adding the person', function () {
        actAs($this->a['eastAdmin']);
        $locks = ($this->locks)(fn () => app(Recipients::class)->add('Pat Customer', $this->a['east']->id, $this->a['eastAdmin']));

        expect(array_search('contracts', $locks, true))->toBeLessThan(array_search('accounts', $locks, true));
    });

    it('refuses a deactivated account and another contract’s account, and adds nobody', function () {
        actAs($this->a['eastAdmin']);
        $people = Membership::query()->count();

        expect(fn () => app(Recipients::class)->add('Pat', $this->accountB->id, $this->a['eastAdmin']))->toThrow(ClientAccessRefused::class);

        DB::table('accounts')->where('id', $this->a['east']->id)->update(['deleted_at' => now()]);
        expect(fn () => app(Recipients::class)->add('Pat', $this->a['east']->id, $this->a['eastAdmin']))->toThrow(ClientAccessRefused::class)
            ->and(Membership::query()->count())->toBe($people);
    });
});

describe('allowance rules for a site', function () {
    it('locks the contract, then the site, then the group', function () {
        $locks = ($this->locks)(fn () => app(AllowanceRules::class)->saveRules($this->groupA, [['kind' => 'starter', 'quantity' => 2, 'account_id' => $this->a['east']->id]], $this->staff));

        expect(array_search('contracts', $locks, true))->toBeLessThan(array_search('accounts', $locks, true))
            ->and(array_search('accounts', $locks, true))->toBeLessThan(array_search('allowance_groups', $locks, true));
    });

    it('refuses a deactivated site and another contract’s site, and keeps the rules it had', function () {
        app(AllowanceRules::class)->saveRules($this->groupA, [['kind' => 'starter', 'quantity' => 1]], $this->staff);
        $before = allowanceData();

        expect(fn () => app(AllowanceRules::class)->saveRules($this->groupA, [['kind' => 'starter', 'quantity' => 2, 'account_id' => $this->accountB->id]], $this->staff))->toThrow(AllowanceRefused::class, 'this contract’s sites');

        DB::table('accounts')->where('id', $this->a['east']->id)->update(['deleted_at' => now()]);
        expect(fn () => app(AllowanceRules::class)->saveRules($this->groupA, [['kind' => 'starter', 'quantity' => 2, 'account_id' => $this->a['east']->id]], $this->staff))->toThrow(AllowanceRefused::class)
            ->and(allowanceData())->toBe($before);
    });
});

describe('inviting a main admin', function () {
    it('refuses staff who may not see the contract, even with the invite permission, and creates nobody', function () {
        $limited = limitedStaff([ClientInvitations::STAFF_PERMISSION], [$this->b['contract']]);
        signedIn($limited);
        DB::table('contract_user')->where('contract_id', $this->a['contract']->id)->update(['deactivated_at' => now(), 'is_main_admin' => false, 'client_role_id' => $this->a['userRole']->id]);
        $users = User::query()->count();

        expect(fn () => app(ClientInvitations::class)->inviteMainAdmin($this->a['contract'], 'Ada', 'ada@example.test', $this->a['main']->id, $limited))->toThrow(AuthorizationException::class)
            ->and(User::query()->count())->toBe($users);
    });

    it('allows staff who may see it', function () {
        $limited = limitedStaff([ClientInvitations::STAFF_PERMISSION], [$this->a['contract']]);
        signedIn($limited);
        DB::table('contract_user')->where('contract_id', $this->a['contract']->id)->update(['deactivated_at' => now(), 'is_main_admin' => false, 'client_role_id' => $this->a['userRole']->id]);

        expect(app(ClientInvitations::class)->inviteMainAdmin($this->a['contract'], 'Ada', 'ada@example.test', $this->a['main']->id, $limited)->is_main_admin)->toBeTrue();
    });
});
