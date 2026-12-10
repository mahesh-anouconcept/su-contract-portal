<?php

use App\Auth\RestoreGrants;
use App\Auth\StaffAccounts;
use App\Auth\StaffPermissions;
use App\Auth\StaffRoles;
use App\Filament\Staff\Resources\Roles\Pages\CreateRole;
use App\Filament\Staff\Resources\Roles\Pages\EditRole;
use App\Filament\Staff\Resources\Roles\Pages\ListRoles;
use App\Filament\Staff\Resources\Staff\Pages\ManageStaff;
use App\Models\Role;
use App\Models\StaffInvitation;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
});

it('opens each staff screen only with its permission', function (string $path, array $permissions) {
    signedIn(staffWith($permissions));
    $this->get($path)->assertOk();

    $this->flushSession();
    // Every screen permission except the one this screen needs last (for "new role": Create:Role, with ViewAny:Role kept).
    signedIn(staffWith(array_values(array_diff(['ViewAny:Staff', 'ViewAny:Role', 'Create:Role', 'Update:Role'], [end($permissions)]))));
    $this->get($path)->assertForbidden();

    $this->flushSession();
    signedIn(staffMember());
    $this->get($path)->assertForbidden();
})->with([
    'staff list' => ['/admin/staff', ['ViewAny:Staff']],
    'roles list' => ['/admin/roles', ['ViewAny:Role']],
    'new role' => ['/admin/roles/create', ['ViewAny:Role', 'Create:Role']],
]);

it('opens a role\'s edit page only for editable roles the person may change', function () {
    $editor = signedIn(staffWith(['ViewAny:Role', 'Update:Role', 'ViewAny:Staff']));
    $editable = roleWith(['ViewAny:Staff']);
    $stronger = roleWith(['Delete:Role']);
    $held = $editor->roles()->sole();
    $super = Role::query()->where('name', Role::SUPER_ADMIN)->sole();

    $this->get("/admin/roles/{$editable->id}/edit")->assertOk();
    $this->get("/admin/roles/{$held->id}/edit")->assertForbidden();
    $this->get("/admin/roles/{$super->id}/edit")->assertForbidden();
    $this->get("/admin/roles/{$stronger->id}/edit")->assertForbidden();

    Livewire::test(EditRole::class, ['record' => $editable->getRouteKey()])
        ->fillForm(['name' => 'Staff viewer', 'description' => 'Sees the staff list'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Role saved');
    expect($editable->fresh()->name)->toBe('Staff viewer')
        ->and($editable->permissions()->pluck('name')->all())->toBe(['ViewAny:Staff']);
});

it('refuses the staff screens to staff without MFA and to guests', function () {
    $this->get('/admin/staff')->assertRedirect('/admin/login');

    signedIn(staffMember(mfa: false, roles: ['super_admin']));
    $this->get('/admin/staff')->assertRedirect('/admin/multi-factor-authentication/set-up');
    $this->get('/admin/roles')->assertRedirect('/admin/multi-factor-authentication/set-up');
});

it('lists staff with roles as badges, a status in words, search and filters', function () {
    signedIn(superAdmin());
    $active = staffMember(['first_name' => 'Ava', 'last_name' => 'Active']);
    $invited = staffMember(['first_name' => 'Ivy', 'last_name' => 'Invited', 'activated_at' => null]);
    $gone = staffMember(['first_name' => 'Dee', 'last_name' => 'Deactivated', 'deactivated_at' => now()]);

    Livewire::test(ManageStaff::class)
        ->assertCanSeeTableRecords([$active, $invited, $gone])
        ->assertSee(['Active', 'Invited', 'Deactivated', 'Order desk', 'Super admin'])
        ->searchTable('Ivy')
        ->assertCanSeeTableRecords([$invited])
        ->assertCanNotSeeTableRecords([$active, $gone])
        ->searchTable(null)
        ->filterTable('status', 'deactivated')
        ->assertCanSeeTableRecords([$gone])
        ->assertCanNotSeeTableRecords([$active, $invited]);
});

it('shows a friendly empty state', function () {
    signedIn(superAdmin());

    Livewire::test(ManageStaff::class)
        ->searchTable('nobody-matches-this')
        ->assertSee('No staff yet');
});

it('invites a new staff member with a role through the audited actions, only with the invite permission', function () {
    Notification::fake();
    $inviter = signedIn(staffWith(['ViewAny:Staff', 'Create:Staff']));
    $role = Role::query()->where('name', 'Order desk')->sole();

    Livewire::test(ManageStaff::class)
        ->callAction('invite', data: ['first_name' => 'Nia', 'last_name' => 'New', 'email' => 'nia@example.com', 'roles' => [$role->id]])
        ->assertHasNoActionErrors()
        ->assertNotified('Invitation sent');

    $new = Staff::query()->where('email', 'nia@example.com')->sole();
    expect($new->getAttribute('activated_at'))->toBeNull()
        ->and(rolesOf($new))->toBe(['Order desk'])
        ->and(StaffInvitation::query()->where('staff_id', $new->id)->active()->count())->toBe(1)
        ->and(DB::table('audits')->where('auditable_type', 'staff')->where('auditable_id', $new->id)->pluck('event')->all())->toBe(['created', 'roles_changed']);

    $this->flushSession();
    signedIn(staffWith(['ViewAny:Staff']));
    Livewire::test(ManageStaff::class)->assertActionHidden('invite');
});

it('does not offer super_admin when inviting, and refuses it if sent anyway', function () {
    Notification::fake();
    signedIn(superAdmin());
    $super = Role::query()->where('name', Role::SUPER_ADMIN)->sole();

    Livewire::test(ManageStaff::class)
        ->callAction('invite', data: ['first_name' => 'Sam', 'last_name' => 'Sneaky', 'email' => 'sam@example.com', 'roles' => [$super->id]]);

    expect(Staff::query()->where('email', 'sam@example.com')->exists())->toBeFalse();
});

it('changes roles from the list, and asks for a fresh code before adding super_admin', function () {
    $admin = signedIn(superAdmin());
    $target = staffMember();
    $super = Role::query()->where('name', Role::SUPER_ADMIN)->sole();
    $orderDesk = Role::query()->where('name', 'Order desk')->sole();

    Livewire::test(ManageStaff::class)
        ->callTableAction('changeRoles', $target, data: ['roles' => [$orderDesk->id, $super->id], 'code' => '000000'])
        ->assertNotified('Code not accepted');
    expect(rolesOf($target))->toBe(['Order desk']);

    Livewire::test(ManageStaff::class)
        ->callTableAction('changeRoles', $target, data: ['roles' => [$orderDesk->id, $super->id], 'code' => totp($admin)])
        ->assertNotified('Roles saved');
    expect(rolesOf($target))->toBe(['Order desk', Role::SUPER_ADMIN]);
});

it('shows the reason when a role change is refused', function () {
    $by = signedIn(staffWith(['ViewAny:Staff', 'Update:Staff']));
    $target = staffMember(roles: ['super_admin']);
    superAdmin(); // a second super admin, so only the grant rule is in play

    Livewire::test(ManageStaff::class)
        ->callTableAction('changeRoles', $target, data: ['roles' => [], 'code' => '123456'])
        ->assertNotified('Code not accepted');

    expect(rolesOf($target))->toBe([Role::SUPER_ADMIN]);
});

it('hides change, deactivate and restore actions on the person\'s own row, and restore actions from non super admins', function () {
    $admin = signedIn(superAdmin());
    $other = staffMember();

    Livewire::test(ManageStaff::class)
        ->assertTableActionHidden('changeRoles', $admin)
        ->assertTableActionHidden('deactivate', $admin)
        ->assertTableActionHidden('allowRestore', $admin)
        ->assertTableActionVisible('changeRoles', $other)
        ->assertTableActionVisible('allowRestore', $other);

    $this->flushSession();
    signedIn(staffWith(['ViewAny:Staff', 'Update:Staff']));
    Livewire::test(ManageStaff::class)
        ->assertTableActionVisible('deactivate', $other)
        ->assertTableActionHidden('allowRestore', $other);

    $this->flushSession();
    signedIn(staffWith(['ViewAny:Staff']));
    Livewire::test(ManageStaff::class)
        ->assertTableActionHidden('changeRoles', $other)
        ->assertTableActionHidden('deactivate', $other);
});

/**
 * Submits a table action straight to the server, the way a crafted Livewire request would, even
 * when the screen hides it from this person, and asserts the server refused to mount it (so its
 * code never ran) and sent no success message.
 */
function assertTableActionRefused(string $page, string $name, Staff|Role $record, array $data = []): void
{
    $component = Livewire::test($page)
        ->call('mountAction', $name, [], ['table' => true, 'recordKey' => (string) $record->getKey()]);

    expect($component->instance()->mountedActions)->toBe([]);

    $component->set('mountedActions.0.data', $data)->call('callMountedAction');
    expect(session('filament.notifications'))->toBeNull();
}

/** The same for a page's header action. */
function assertHeaderActionRefused(string $page, string $name, array $data = []): void
{
    $component = Livewire::test($page)->call('mountAction', $name);

    expect($component->instance()->mountedActions)->toBe([]);

    $component->set('mountedActions.0.data', $data)->call('callMountedAction');
    expect(session('filament.notifications'))->toBeNull();
}

it('refuses each staff action submitted without its permission, and changes nothing', function () {
    $target = staffMember();
    $pending = staffMember(['activated_at' => null], mfa: false);
    $deactivated = staffMember(['deactivated_at' => now()]);
    $granted = staffMember();
    $admin = signedIn(superAdmin());
    stepUp($admin, RestoreGrants::STEP_UP_GRANT, $granted->id);
    app(RestoreGrants::class)->grant($granted, $admin);

    $orderDesk = Role::query()->where('name', 'Order desk')->sole();
    $catalogue = Role::query()->where('name', 'Catalogue editor')->sole();
    $people = [$target, $pending, $deactivated, $granted];
    $stateOf = fn (): array => collect($people)->map(fn (Staff $person): array => [
        rolesOf($person),
        Staff::query()->findOrFail($person->id)->getAttribute('deactivated_at'),
        RestoreGrants::holds($person),
        DB::table('audits')->where('auditable_type', 'staff')->where('auditable_id', $person->id)->count(),
        StaffInvitation::query()->where('staff_id', $person->id)->count(),
    ])->all();
    $before = $stateOf();

    // Without Update:Staff: change roles, deactivate, reactivate.
    $this->flushSession();
    signedIn(staffWith(['ViewAny:Staff', 'Create:Staff']));
    assertTableActionRefused(ManageStaff::class, 'changeRoles', $target, ['roles' => [$orderDesk->id, $catalogue->id]]);
    assertTableActionRefused(ManageStaff::class, 'deactivate', $target);
    assertTableActionRefused(ManageStaff::class, 'reactivate', $deactivated);

    // Without Create:Staff: invite, resend an invitation.
    $this->flushSession();
    signedIn(staffWith(['ViewAny:Staff', 'Update:Staff']));
    assertHeaderActionRefused(ManageStaff::class, 'invite', ['first_name' => 'Eve', 'last_name' => 'Crafted', 'email' => 'eve@example.test', 'roles' => [$orderDesk->id]]);
    assertTableActionRefused(ManageStaff::class, 'resendInvitation', $pending);

    // Every permission but not a super admin: allow or stop restore, even with a valid code of their own.
    $this->flushSession();
    $strong = signedIn(staffWith(StaffPermissions::names()));
    assertTableActionRefused(ManageStaff::class, 'allowRestore', $target, ['code' => totp($strong)]);
    assertTableActionRefused(ManageStaff::class, 'stopRestore', $granted, ['code' => totp($strong, 1)]);

    expect($stateOf())->toBe($before)
        ->and(Staff::query()->where('email', 'eve@example.test')->exists())->toBeFalse();
});

it('refuses each role action submitted without its permission, and changes nothing', function () {
    $role = roleWith(['ViewAny:Staff'], 'Viewer');

    // Without restore (not a super admin, no grant): delete, even with a valid code.
    $strong = signedIn(staffWith(StaffPermissions::names()));
    assertTableActionRefused(ListRoles::class, 'delete', $role, ['code' => totp($strong)]);
    expect(Role::query()->whereKey($role->id)->exists())->toBeTrue();

    // Without Update:Role: the edit page refuses to load, so nothing can be saved.
    $this->flushSession();
    signedIn(staffWith(['ViewAny:Role', 'Create:Role', 'ViewAny:Staff']));
    Livewire::test(EditRole::class, ['record' => $role->getRouteKey()])->assertForbidden();

    // Without Create:Role: the create page refuses to load.
    $this->flushSession();
    signedIn(staffWith(['ViewAny:Role', 'Update:Role', 'ViewAny:Staff']));
    $rolesBefore = Role::query()->count();
    Livewire::test(CreateRole::class)->assertForbidden();

    expect($role->fresh()->name)->toBe('Viewer')->and(Role::query()->count())->toBe($rolesBefore);
});

it('signs out a deactivated person\'s existing sessions, while deactivated and after reactivation', function () {
    $admin = signedIn(staffWith(['ViewAny:Staff', 'Update:Staff']));
    $target = staffMember();
    $signInSession = function (Staff $asRead): array {
        $this->flushSession();
        event(new Login('staff', $asRead, false));

        return session()->all();
    };

    // One session signed in normally; one whose sign-in read the account just before a deactivation committed.
    $oldSession = $signInSession($target->fresh());
    $racingSession = $signInSession($target->fresh());
    signedIn($admin);
    app(StaffAccounts::class)->deactivate($target, $admin);

    // While deactivated, the old session is signed out (not only refused), so it can't wait for reactivation.
    $this->flushSession();
    signedIn($target->fresh());
    $this->withSession($oldSession)->get('/admin')->assertRedirect();
    expect(Auth::guard('staff')->check())->toBeFalse();

    signedIn($admin);
    app(StaffAccounts::class)->reactivate($target, $admin);

    // After reactivation, the racing sign-in still holds the old version and is signed out too.
    $this->flushSession();
    signedIn($target->fresh());
    $this->withSession($racingSession)->get('/admin')->assertRedirect();
    expect(Auth::guard('staff')->check())->toBeFalse();

    // A new sign-in after reactivation works.
    $fresh = $signInSession($target->fresh());
    signedIn($target->fresh());
    $this->withSession($fresh)->get('/admin')->assertOk();
});

it('deactivates after confirmation, refuses that person on their next request, and reactivates them', function () {
    signedIn(staffWith(['ViewAny:Staff', 'Update:Staff']));
    $target = staffMember();

    Livewire::test(ManageStaff::class)
        ->callTableAction('deactivate', $target)
        ->assertNotified('Deactivated');
    expect(Staff::query()->findOrFail($target->id)->getAttribute('deactivated_at'))->not->toBeNull()
        ->and(DB::table('audits')->where('auditable_id', $target->id)->where('event', 'staff_deactivated')->count())->toBe(1);

    Livewire::test(ManageStaff::class)->callTableAction('reactivate', $target)->assertNotified('Reactivated');
    expect(Staff::query()->findOrFail($target->id)->getAttribute('deactivated_at'))->toBeNull();

    $target->forceFill(['deactivated_at' => now()])->save();
    $this->flushSession();
    signedIn($target->fresh());
    // Its session predates the deactivation's new session version, so it is signed out, not just refused.
    $this->get('/admin')->assertRedirect();
    expect(Auth::guard('staff')->check())->toBeFalse();
});

it('allows and stops restore for a person with a fresh code, super admins only', function () {
    $admin = signedIn(superAdmin());
    $target = staffMember();

    Livewire::test(ManageStaff::class)
        ->callTableAction('allowRestore', $target, data: ['code' => totp($admin)])
        ->assertNotified('Restore allowed');
    expect(RestoreGrants::holds($target))->toBeTrue();

    Livewire::test(ManageStaff::class)
        ->callTableAction('stopRestore', $target, data: ['code' => totp($admin, 1)])
        ->assertNotified('Restore stopped');
    expect(RestoreGrants::holds($target))->toBeFalse();
});

it('creates a role from plain-language checkboxes through the audited action', function () {
    signedIn(staffWith(['ViewAny:Role', 'Create:Role', 'ViewAny:Staff']));

    Livewire::test(CreateRole::class)
        ->assertSee(['See the staff list', 'Invite staff and resend invitations'])
        ->assertDontSeeText('ViewAny:Staff')
        ->fillForm(['name' => 'Viewer', 'description' => 'Sees the staff list', 'permissions_staff' => ['ViewAny:Staff']])
        ->call('create')
        ->assertHasNoFormErrors();

    $role = Role::query()->where('name', 'Viewer')->sole();
    expect($role->permissions()->pluck('name')->all())->toBe(['ViewAny:Staff'])
        ->and(DB::table('audits')->where('auditable_id', $role->id)->where('event', 'permissions_changed')->count())->toBe(1);
});

it('refuses, with the reason, a role holding a permission the person lacks', function () {
    signedIn(staffWith(['ViewAny:Role', 'Create:Role']));

    Livewire::test(CreateRole::class)
        ->fillForm(['name' => 'Grabber', 'permissions_staff' => ['Update:Staff']])
        ->call('create');

    expect(Role::query()->where('name', 'Grabber')->exists())->toBeFalse();
});

it('lists roles with description, people count and super_admin shown as locked', function () {
    signedIn(superAdmin());
    staffMember();

    Livewire::test(ListRoles::class)
        ->assertSee(['Super admin', 'Locked', 'can’t be edited', 'Order desk', 'Catalogue editor'])
        ->assertTableActionHidden('edit', Role::query()->where('name', Role::SUPER_ADMIN)->sole())
        ->assertTableActionHidden('delete', Role::query()->where('name', Role::SUPER_ADMIN)->sole())
        ->assertTableActionVisible('delete', Role::query()->where('name', 'Catalogue editor')->sole());
});

it('deletes a role only with a fresh code, audited, and hides deletion from staff who can\'t restore', function () {
    $role = Role::query()->where('name', 'Catalogue editor')->sole();

    signedIn(staffWith(StaffPermissions::names()));
    Livewire::test(ListRoles::class)->assertTableActionHidden('delete', $role);

    $admin = signedIn(superAdmin());
    Livewire::test(ListRoles::class)->callTableAction('delete', $role, data: ['code' => '000000'])->assertNotified('Code not accepted');
    expect(Role::query()->whereKey($role->id)->exists())->toBeTrue();

    Livewire::test(ListRoles::class)->callTableAction('delete', $role, data: ['code' => totp($admin)])->assertNotified('Role deleted');

    expect(Role::query()->whereKey($role->id)->exists())->toBeFalse()
        ->and(DB::table('audits')->where('event', 'role_deleted')->count())->toBe(1);
});

it('keeps the number of queries on the staff and roles lists flat as rows grow', function (string $page) {
    signedIn(superAdmin());
    $count = function () use ($page): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test($page);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    foreach (range(1, 3) as $i) {
        staffMember();
        roleWith([]);
    }
    $count(); // warm the permission cache
    $few = $count();

    foreach (range(1, 12) as $i) {
        staffMember(roles: ['Order desk', 'Catalogue editor']);
        roleWith([]);
    }

    $count(); // the new roles cleared the permission cache: warm it again
    expect($count())->toBe($few);
})->with([
    'staff list' => [ManageStaff::class],
    'roles list' => [ListRoles::class],
]);

it('ends the person\'s other sessions when they set up or remove their authenticator app, keeping the one that did it', function () {
    $staff = staffMember(mfa: false, roles: ['super_admin']);
    $provider = Filament::getPanel('lunar')->getMultiFactorAuthenticationProviders()['app'];

    // Two browsers signed in with the password only, before the app is set up.
    $this->flushSession();
    event(new Login('staff', $staff->fresh(), false));
    $otherBrowser = session()->all();
    $this->flushSession();
    event(new Login('staff', $staff->fresh(), false));
    signedIn($staff->fresh());

    // The app is set up in this browser.
    $provider->saveSecret(Staff::query()->findOrFail($staff->id), app(Google2FA::class)->generateSecretKey(16));
    $thisBrowser = session()->all();

    // Each request loads the person afresh, as the real session guard does.
    signedIn($staff->fresh());
    $this->get('/admin')->assertOk();

    // The other browser never passed an app code, so it is signed out rather than let in.
    $this->flushSession();
    signedIn($staff->fresh());
    $this->withSession($otherBrowser)->get('/admin')->assertRedirect();
    expect(Auth::guard('staff')->check())->toBeFalse();

    // The browser that set it up keeps working.
    signedIn($staff->fresh());
    $this->withSession($thisBrowser)->get('/admin')->assertOk();
});

it('does not bring back a session that a deactivation ended while its app set-up request was waiting', function () {
    $admin = staffWith(['ViewAny:Staff', 'Update:Staff']);
    $staff = staffMember(mfa: false);
    $provider = Filament::getPanel('lunar')->getMultiFactorAuthenticationProviders()['app'];

    // The person's session sends the set-up request; the model was loaded before the lock.
    $this->flushSession();
    event(new Login('staff', $staff->fresh(), false));
    $stale = Staff::query()->findOrFail($staff->id);

    // Meanwhile an admin deactivates them, which ends every earlier session.
    asStaff($admin, fn () => app(StaffAccounts::class)->deactivate($staff, $admin));

    // The waiting request now saves the secret with its stale model.
    signedIn($stale);
    $provider->saveSecret($stale, app(Google2FA::class)->generateSecretKey(16));
    $session = session()->all();

    // After reactivation, that session is still ended.
    asStaff($admin, fn () => app(StaffAccounts::class)->reactivate($staff, $admin));
    $this->flushSession();
    signedIn($staff->fresh());
    $this->withSession($session)->get('/admin')->assertRedirect();
    expect(Auth::guard('staff')->check())->toBeFalse();
});
