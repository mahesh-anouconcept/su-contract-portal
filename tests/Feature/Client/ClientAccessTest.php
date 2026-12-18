<?php

use App\Auth\ClientAccess;
use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions as P;
use App\Auth\RestoreGrants;
use App\Auth\StaffRoleRefused;
use App\Http\Middleware\ClientPanelAccess;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->access = app(ClientAccess::class);
    $this->w = clientWorld();
});

it('limits permissions to the contract ceiling, at check time', function () {
    $w = $this->w;
    expect($this->access->can($w['eastAdmin'], P::INVITE_PEOPLE))->toBeTrue()
        ->and($this->access->permissionsOf($w['owner']))->toBe(P::all());

    // Who can order is "Both" in the builder's defaults, so the publish adds ordering for other people (asked once, in Who can order).
    setCeiling($w['contract'], [P::ORDER_OWN]);

    expect($this->access->can($w['eastAdmin'], P::INVITE_PEOPLE))->toBeFalse()
        ->and($this->access->permissionsOf($w['owner']))->toBe([P::ORDER_OWN, P::ORDER_FOR_OTHERS])
        ->and($this->access->permissionsOf($w['eastUser']))->toBe([P::ORDER_OWN]);

    setCeiling($w['contract'], null);
    expect($this->access->permissionsOf($w['owner']))->toBe([]);
});

it('keeps the ceiling in force until a newer version starts, then switches on its date', function () {
    $w = $this->w;
    $tomorrow = now('Australia/Sydney')->addDay()->toDateString();

    inContract($w['contract'], fn () => publishContractVersion([...contractParts(), 'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => [P::ORDER_OWN]]]]], on: $tomorrow));

    expect($this->access->ceiling())->toBe(P::all())
        ->and($this->access->can($w['eastAdmin'], P::INVITE_PEOPLE))->toBeTrue();

    $this->travelTo(now('Australia/Sydney')->addDay()->startOfDay()->utc()->addMinute());
    $this->access->forgetCeilings();

    expect($this->access->ceiling())->toBe([P::ORDER_OWN, P::ORDER_FOR_OTHERS]) // Who can order is "Both" in the builder's defaults
        ->and($this->access->can($w['eastAdmin'], P::INVITE_PEOPLE))->toBeFalse();
});

it('gives clients no permissions before the first version starts, and when none exists', function () {
    $contract = Contract::factory()->create();
    app(ContractContext::class)->set($contract);
    $this->access->forgetCeilings();

    expect($this->access->ceiling())->toBe([]);

    inContract($contract, fn () => publishContractVersion([...contractParts(), 'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => P::all()]]]], on: now('Australia/Sydney')->addDays(2)->toDateString()));

    expect($this->access->ceiling())->toBe([]);

    $this->travelTo(now('Australia/Sydney')->addDays(2)->startOfDay()->utc()->addMinute());
    $this->access->forgetCeilings();

    expect($this->access->ceiling())->toBe(P::all());
});

it('asks for the live version once per request, not once per permission check', function () {
    $w = $this->w;
    $this->access->forgetCeilings();
    DB::enableQueryLog();

    foreach ([P::ORDER_OWN, P::VIEW_PEOPLE, P::INVITE_PEOPLE] as $permission) {
        $this->access->can($w['eastAdmin'], $permission);
    }

    $versionReads = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'contract_versions'))->count();
    DB::disableQueryLog();

    expect($versionReads)->toBe(1);
});

it('ignores unknown or catalogue permission names in a ceiling or role', function () {
    setCeiling($this->w['contract'], [P::ORDER_OWN, 'Update:Product', 'restore.any']);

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

    setCeiling($w['contract'], [P::ORDER_OWN]);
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

it('lets only a super admin with a fresh code allow restore, for a contract’s main admin only', function () {
    $w = $this->w;
    $grants = app(RestoreGrants::class);
    $owner = $w['owner'];
    auth('web')->logout();

    $admin = signedIn(superAdmin());
    expect(fn () => $grants->setClientRestore($owner, true, $admin))->toThrow(StaffRoleRefused::class, 'fresh code');

    stepUp($admin, RestoreGrants::STEP_UP_CLIENT, $owner->id);
    $grants->setClientRestore($owner, true, $admin);
    expect($owner->fresh()->can_restore)->toBeTrue();

    stepUp($admin, RestoreGrants::STEP_UP_CLIENT, $w['eastAdmin']->id, steps: 1);
    expect(fn () => $grants->setClientRestore($w['eastAdmin'], true, $admin))->toThrow(StaffRoleRefused::class, 'main admin');

    $staff = signedIn(staffWith(['Create:Membership']));
    expect(fn () => $grants->setClientRestore($owner, false, $staff))->toThrow(StaffRoleRefused::class, 'super admin');
    expect($owner->fresh()->can_restore)->toBeTrue();
});

it('takes the staff-access lock before reading the staff actor in client-side staff actions', function (Closure $change) {
    $w = $this->w;
    $w['owner']->forceFill(['deactivated_at' => now()])->save();
    $owner = $w['owner'];
    auth('web')->logout();
    Notification::fake();
    $by = signedIn(superAdmin());

    DB::enableQueryLog();
    try {
        $change($by, $w, $owner);
    } catch (Throwable) {
        // A refusal still has to come after the lock.
    }
    $queries = collect(DB::getQueryLog())->pluck('query')->values();
    DB::disableQueryLog();

    $lock = $queries->search(fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock'));
    $firstRead = $queries->search(fn (string $sql): bool => preg_match('/from "(lunar_staff|roles|model_has_roles|permissions)"/', $sql) === 1);

    expect($lock)->not->toBeFalse()->and($lock)->toBeLessThan($firstRead);
})->with([
    'invite a main admin' => [fn ($by, $w) => app(ClientInvitations::class)->inviteMainAdmin($w['contract'], 'Olga', 'olga@example.test', $w['main']->id, $by)],
    'allow client restore' => [fn ($by, $w, $owner) => app(RestoreGrants::class)->setClientRestore($owner, false, $by)],
]);

it('signs out a client person’s other sessions when they set up or remove their authenticator app', function () {
    $w = $this->w;
    $user = User::find($w['eastUser']->user_id);
    $provider = Filament\Facades\Filament::getPanel('portal')->getMultiFactorAuthenticationProviders()['app'];

    // Two sessions at version 0; the one making the change keeps going.
    actAs($w['eastUser']);
    session()->put(ClientPanelAccess::SESSION_VERSION, 0);
    $provider->saveSecret($user, null);

    expect($user->fresh()->session_version)->toBe(1)
        ->and(session(ClientPanelAccess::SESSION_VERSION))->toBe(1);

    $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
    app(ContractContext::class)->clear();
    $this->flushSession();
    $this->actingAs($user->fresh(), 'web');
    $this->withSession([ClientPanelAccess::SESSION_VERSION => 0])->get('/')->assertRedirect('/login');
    $this->assertGuest('web');
});

it('refuses adding a person to, or moving a person to, a deactivated account', function () {
    $w = $this->w;
    $leaf = inContract($w['contract'], fn () => tap(Account::factory()->create(['name' => 'Closed', 'parent_id' => $w['east']->parent_id]))->delete());
    actAs($w['owner']);

    expect(fn () => $this->access->addPerson('Ed', 'ed@example.test', $leaf->id, $w['userRole']->id, $w['owner']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->access->moveAccount($w['eastUser'], $leaf->id, $w['owner']))->toThrow(AuthorizationException::class)
        ->and(User::query()->where('email', 'ed@example.test')->exists())->toBeFalse()
        ->and($w['eastUser']->fresh()->account_id)->toBe($w['east']->id);
});
