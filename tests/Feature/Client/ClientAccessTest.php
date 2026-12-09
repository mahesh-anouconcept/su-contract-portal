<?php

use App\Auth\ClientAccess;
use App\Auth\ClientAccessRefused;
use App\Auth\ClientPermissions as P;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;

/**
 * Contract with a main account and two branches. Roles: Branch admin (50) and User (10).
 * People: main admin, a branch admin and a user in each branch.
 *
 * @return array<string, mixed>
 */
function clientWorld(?array $ceiling = null): array
{
    $contract = Contract::factory()->create(['client_ceiling' => $ceiling ?? P::all()]);
    app(ContractContext::class)->set($contract);

    $main = Account::factory()->create(['name' => 'Head office']);
    $east = Account::factory()->create(['name' => 'East', 'parent_id' => $main->id]);
    $west = Account::factory()->create(['name' => 'West', 'parent_id' => $main->id]);
    $branchAdmin = ClientRole::factory()->create(['name' => 'Branch admin', 'level' => 50, 'permissions' => [
        P::ORDER_OWN, P::VIEW_PEOPLE, P::INVITE_PEOPLE, P::ASSIGN_ROLES, P::DEACTIVATE_PEOPLE, P::APPROVE_ORDERS,
    ]]);
    $user = ClientRole::factory()->create(['name' => 'User', 'level' => 10, 'permissions' => [P::ORDER_OWN]]);

    return [
        'contract' => $contract, 'main' => $main, 'east' => $east, 'west' => $west,
        'branchAdminRole' => $branchAdmin, 'userRole' => $user,
        'owner' => clientMember($main, null, mainAdmin: true),
        'eastAdmin' => clientMember($east, $branchAdmin),
        'eastUser' => clientMember($east, $user),
        'westAdmin' => clientMember($west, $branchAdmin),
        'westUser' => clientMember($west, $user),
    ];
}

/** An activated client person with MFA, in the current contract. */
function clientMember(Account $account, ?ClientRole $role, bool $mainAdmin = false): Membership
{
    $user = User::factory()->create();
    $user->forceFill(['activated_at' => now(), 'app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();

    $membership = new Membership;
    $membership->forceFill([
        'user_id' => $user->id, 'account_id' => $account->id,
        'client_role_id' => $role?->id, 'is_main_admin' => $mainAdmin,
    ])->save();

    return $membership->fresh();
}

function actAs(Membership $membership): Membership
{
    test()->actingAs(User::query()->findOrFail($membership->user_id), 'web');

    return $membership;
}

beforeEach(function () {
    $this->access = app(ClientAccess::class);
    $this->w = clientWorld();
});

it('limits permissions to the contract ceiling, at check time', function () {
    $w = $this->w;
    expect($this->access->can($w['eastAdmin'], P::INVITE_PEOPLE))->toBeTrue()
        ->and($this->access->permissionsOf($w['owner']))->toBe(P::all());

    $w['contract']->forceFill(['client_ceiling' => [P::ORDER_OWN]])->save();

    expect($this->access->can($w['eastAdmin'], P::INVITE_PEOPLE))->toBeFalse()
        ->and($this->access->permissionsOf($w['owner']))->toBe([P::ORDER_OWN])
        ->and($this->access->permissionsOf($w['eastUser']))->toBe([P::ORDER_OWN]);

    $w['contract']->forceFill(['client_ceiling' => null])->save();
    expect($this->access->permissionsOf($w['owner']))->toBe([]);
});

it('ignores unknown or catalogue permission names in a ceiling or role', function () {
    $this->w['contract']->forceFill(['client_ceiling' => [P::ORDER_OWN, 'Update:Product', 'restore.any']])->save();

    expect($this->access->ceiling())->toBe([P::ORDER_OWN]);
});

it('gives a deactivated person no permissions', function () {
    $m = $this->w['eastAdmin'];
    $m->forceFill(['deactivated_at' => now()])->save();

    expect($this->access->permissionsOf($m))->toBe([]);
});

it('shows people below your level in your own subtree only: see down, never sideways', function () {
    $w = $this->w;
    $ids = fn (Membership $viewer) => $this->access->visibleTo($viewer)->pluck('id')->sort()->values()->all();

    expect($ids($w['owner']))->toBe(collect([$w['eastAdmin'], $w['eastUser'], $w['westAdmin'], $w['westUser']])->pluck('id')->sort()->values()->all())
        ->and($ids($w['eastAdmin']))->toBe([$w['eastUser']->id])
        ->and($ids($w['westAdmin']))->toBe([$w['westUser']->id])
        ->and($ids($w['eastUser']))->toBe([]);
});

it('lets only the main admin build roles, within the ceiling', function () {
    $w = $this->w;
    actAs($w['owner']);
    $role = $this->access->saveRole(null, 'Store manager', 30, [P::ORDER_OWN, P::VIEW_PEOPLE], $w['owner']);
    expect($role->permissions)->toBe([P::ORDER_OWN, P::VIEW_PEOPLE]);

    expect(fn () => $this->access->saveRole(null, 'Bad', 30, ['Update:Product'], $w['owner']))->toThrow(ClientAccessRefused::class)
        ->and(fn () => $this->access->saveRole(null, 'Too high', 100, [], $w['owner']))->toThrow(ClientAccessRefused::class);

    $w['contract']->forceFill(['client_ceiling' => [P::ORDER_OWN]])->save();
    expect(fn () => $this->access->saveRole(null, 'Over ceiling', 20, [P::VIEW_PEOPLE], $w['owner']))->toThrow(ClientAccessRefused::class);

    actAs($w['eastAdmin']);
    expect(fn () => $this->access->saveRole(null, 'Mine', 20, [P::ORDER_OWN], $w['eastAdmin']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->access->deleteRole($w['userRole'], $w['eastAdmin']))->toThrow(AuthorizationException::class);
});

it('refuses deleting a role someone holds', function () {
    actAs($this->w['owner']);

    expect(fn () => $this->access->deleteRole($this->w['userRole'], $this->w['owner']))->toThrow(ClientAccessRefused::class, 'still hold');
});

it('lets a branch admin add people to their own branch with a lower role only', function () {
    $w = $this->w;
    actAs($w['eastAdmin']);

    $added = $this->access->addPerson('Ann', 'ann@example.test', $w['east']->id, $w['userRole']->id, $w['eastAdmin']);
    expect($added->account_id)->toBe($w['east']->id)->and($added->client_role_id)->toBe($w['userRole']->id);

    expect(fn () => $this->access->addPerson('Bo', 'bo@example.test', $w['west']->id, $w['userRole']->id, $w['eastAdmin']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->access->addPerson('Cy', 'cy@example.test', $w['east']->id, $w['branchAdminRole']->id, $w['eastAdmin']))->toThrow(ClientAccessRefused::class)
        ->and(fn () => $this->access->addPerson('Di', 'ann@example.test', $w['east']->id, $w['userRole']->id, $w['eastAdmin']))->toThrow(ClientAccessRefused::class);
});

it('refuses a role holding a permission the assigner lacks', function () {
    $w = $this->w;
    actAs($w['owner']);
    $reporter = $this->access->saveRole(null, 'Reporter', 20, [P::VIEW_REPORTS], $w['owner']);

    actAs($w['eastAdmin']);
    expect(fn () => $this->access->assignRole($w['eastUser'], $reporter->id, $w['eastAdmin']))->toThrow(ClientAccessRefused::class);
});

it('refuses acting on peers, people above you, yourself, or another branch', function () {
    $w = $this->w;
    actAs($w['eastAdmin']);

    foreach ([$w['westUser'], $w['westAdmin'], $w['owner']] as $target) {
        expect(fn () => $this->access->setActive($target, false, $w['eastAdmin']))->toThrow(AuthorizationException::class);
    }
    expect(fn () => $this->access->setActive($w['eastAdmin'], false, $w['eastAdmin']))->toThrow(ClientAccessRefused::class);

    $this->access->setActive($w['eastUser'], false, $w['eastAdmin']);
    expect($w['eastUser']->fresh()->isActive())->toBeFalse()
        ->and(User::find($w['eastUser']->user_id)->session_version)->toBe(1);
});

it('refuses users without the permission, and anyone not signed in as themselves', function () {
    $w = $this->w;
    actAs($w['eastUser']);
    expect(fn () => $this->access->addPerson('E', 'e@example.test', $w['east']->id, $w['userRole']->id, $w['eastUser']))->toThrow(AuthorizationException::class);

    // Signed in as the user, claiming to be the owner.
    expect(fn () => $this->access->assignRole($w['eastUser'], $w['userRole']->id, $w['owner']))->toThrow(AuthorizationException::class);
});

it('refuses an admin without MFA, or deactivated', function () {
    $w = $this->w;
    User::find($w['eastAdmin']->user_id)->forceFill(['app_authentication_secret' => null])->save();
    actAs($w['eastAdmin']);
    expect(fn () => $this->access->setActive($w['eastUser'], false, $w['eastAdmin']))->toThrow(AuthorizationException::class);

    actAs($w['owner']);
    $this->access->setActive($w['westAdmin'], false, $w['owner']);
    actAs($w['westAdmin']);
    expect(fn () => $this->access->setActive($w['westUser'], false, $w['westAdmin']))->toThrow(AuthorizationException::class);
});

it('lets only the main admin move people between branches', function () {
    $w = $this->w;
    actAs($w['eastAdmin']);
    expect(fn () => $this->access->moveAccount($w['eastUser'], $w['west']->id, $w['eastAdmin']))->toThrow(AuthorizationException::class);

    actAs($w['owner']);
    $this->access->moveAccount($w['eastUser'], $w['west']->id, $w['owner']);
    expect($w['eastUser']->fresh()->account_id)->toBe($w['west']->id);
});

it('never reaches another contract: records, accounts and roles', function () {
    $a = $this->w;
    $b = clientWorld();   // now in contract B
    actAs($b['owner']);

    expect(Membership::query()->find($a['eastUser']->id))->toBeNull()
        ->and(ClientRole::query()->find($a['userRole']->id))->toBeNull()
        ->and(fn () => $this->access->assignRole($a['eastUser'], $b['userRole']->id, $b['owner']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->access->addPerson('X', 'x@example.test', $a['east']->id, $b['userRole']->id, $b['owner']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->access->assignRole($b['eastUser'], $a['userRole']->id, $b['owner']))->toThrow(ClientAccessRefused::class);
});

it('has the database refuse cross-contract links, two main admins, and restore off the main admin', function () {
    $a = $this->w;
    $b = clientWorld();

    $m = $b['eastUser'];
    expect(fn () => Membership::query()->whereKey($m->id)->toBase()->update(['account_id' => $a['east']->id]))->toThrow(QueryException::class)
        ->and(fn () => Membership::query()->whereKey($m->id)->toBase()->update(['client_role_id' => $a['userRole']->id]))->toThrow(QueryException::class)
        ->and(fn () => Membership::query()->whereKey($m->id)->toBase()->update(['is_main_admin' => true]))->toThrow(QueryException::class)
        ->and(fn () => Membership::query()->whereKey($m->id)->toBase()->update(['can_restore' => true]))->toThrow(QueryException::class);
});
