<?php

use App\Auth\ActingOnBehalf;
use App\Auth\StaffRoleRefused;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\Models\Role;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/*
 * Granting the permission to act on behalf of a client person needs a fresh one-time code, like
 * granting restore: to a role (saveRole) and when a role holding it is given to a person (setRoles).
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    $this->roles = app(StaffRoles::class);
    $this->by = signedIn(superAdmin());
    $this->actingAs($this->by, 'staff');
});

it('refuses adding the permission to a role without a fresh code, and takes a code only once', function () {
    $this->roles->saveRole(null, 'Phone desk', null, ['ViewAny:Membership'], $this->by);
    $role = Role::query()->where('name', 'Phone desk')->sole();
    $with = ['ViewAny:Membership', ActingOnBehalf::PERMISSION];

    expect(fn () => $this->roles->saveRole($role, 'Phone desk', null, $with, $this->by))->toThrow(StaffRoleRefused::class, 'fresh code');

    stepUp($this->by, StaffRoles::STEP_UP_ACT_ON_BEHALF, $role->id);
    $this->roles->saveRole($role, 'Phone desk', null, $with, $this->by);
    expect($role->fresh()->permissions()->pluck('name')->all())->toContain(ActingOnBehalf::PERMISSION);

    // The used code cannot be used again, and removing the permission needs none.
    $this->roles->saveRole($role, 'Phone desk', null, ['ViewAny:Membership'], $this->by);
    expect($role->fresh()->permissions()->pluck('name')->all())->not->toContain(ActingOnBehalf::PERMISSION)
        ->and(fn () => $this->roles->saveRole($role, 'Phone desk', null, $with, $this->by))->toThrow(StaffRoleRefused::class, 'fresh code');
});

it('accepts a code bound to a new role', function () {
    expect(app(StepUp::class)->confirm('staff', StaffRoles::STEP_UP_ACT_ON_BEHALF, StaffRoles::NEW_ROLE, totp($this->by)))->toBeTrue();

    $role = $this->roles->saveRole(null, 'Phone desk', null, [ActingOnBehalf::PERMISSION], $this->by);

    expect($role->permissions()->pluck('name')->all())->toBe([ActingOnBehalf::PERMISSION])
        ->and(DB::table('audits')->where('event', 'permissions_changed')->where('auditable_id', $role->id)->exists())->toBeTrue();
});

it('refuses giving a role that holds the permission to a person without a code, allows it with one, and removing needs none', function () {
    $role = roleWith([ActingOnBehalf::PERMISSION, 'ViewAny:Membership']);
    $target = staffMember(roles: []);

    expect(fn () => $this->roles->setRoles($target, [$role->id], $this->by))->toThrow(StaffRoleRefused::class, 'fresh code')
        ->and(rolesOf($target))->toBe([]);

    stepUp($this->by, StaffRoles::STEP_UP_ACT_ON_BEHALF, $target->id);
    $this->roles->setRoles($target, [$role->id], $this->by);
    expect(rolesOf($target))->toBe([$role->name]);

    $this->roles->setRoles($target, [], $this->by);
    expect(rolesOf($target))->toBe([]);

    // The code was used up.
    expect(fn () => $this->roles->setRoles($target, [$role->id], $this->by))->toThrow(StaffRoleRefused::class, 'fresh code');
});

it('refuses such a role while inviting a new person', function () {
    $role = roleWith([ActingOnBehalf::PERMISSION]);

    expect(fn () => DB::transaction(fn () => $this->roles->createWithRoles(fn (): Staff => Staff::factory()->create(['activated_at' => null]), [$role->id], $this->by)))
        ->toThrow(StaffRoleRefused::class, 'Invite them first');
});

it('shows an open session past its limit as expired', function () {
    $w = actingWorld();
    $session = startActing($w['staff'], $w['eastUser']);
    $this->travel(31)->minutes();
    signedIn($w['staff']);
    app(ContractContext::class)->clear();

    $this->get('/admin/contracts/'.$session->contract->slug.'/people/acting/'.$session->id)->assertOk()->assertSee('Ended (expired)')->assertDontSee('Still open');
});
