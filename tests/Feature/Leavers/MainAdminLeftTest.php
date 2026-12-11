<?php

use App\Auth\ClientAccess;
use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions;
use App\Models\Membership;
use App\Notifications\SystemAlert;
use App\People\Leavers;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

/*
 * Decision 4 (B4a): a main admin who has left. Southern Uniforms can invite a new one at once, the
 * super admin is told when a contract has none, and the old one can never come back beside the new one.
 */

beforeEach(function () {
    Notification::fake();
    config(['emails.alert_to' => 'ops@example.test']);
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00', 'Australia/Sydney'));
    $this->w = leaverWorld();
    $this->activeMainAdmins = fn (int $contract): int => DB::table('contract_user')->where('contract_id', $contract)->where('is_main_admin', true)->whereNull('deactivated_at')->count();
});

it('alerts the super admin when the main admin leaves, and says which contract', function () {
    markAsStaff($this->w['owner'], leaverStaff());

    expect(($this->activeMainAdmins)($this->w['contract']->id))->toBe(0);
    Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
    Notification::assertSentOnDemand(SystemAlert::class, function (SystemAlert $alert) {
        $text = implode(' ', (fn () => $this->lines)->call($alert));

        return str_contains($text, "Contract #{$this->w['contract']->id} has no active main admin");
    });
});

it('does not alert when someone else leaves, or when the leaving is repeated', function () {
    markAsStaff($this->w['eastUser'], leaverStaff());
    Notification::assertSentOnDemandTimes(SystemAlert::class, 0);

    $staff = leaverStaff();
    markAsStaff($this->w['owner'], $staff);
    markAsStaff($this->w['owner'], $staff); // unchanged
    Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
});

it('lets staff invite a new main admin once the old one has left, and refuses before', function () {
    $staff = staffWith(['Leave:Membership', ClientInvitations::STAFF_PERMISSION]);
    signedIn($staff);
    $invite = fn () => app(ClientInvitations::class)->inviteMainAdmin($this->w['contract'], 'New Admin', 'new-admin@example.test', $this->w['main']->id, $staff);

    expect($invite)->toThrow(ClientAccessRefused::class, 'already has a main admin');

    app(Leavers::class)->markAsStaff($this->w['owner'], $staff);
    $new = $invite();

    expect($new->is_main_admin)->toBeTrue()
        ->and(($this->activeMainAdmins)($this->w['contract']->id))->toBe(1);
});

it('refuses to reactivate the old main admin beside a new one', function () {
    $staff = staffWith(['Leave:Membership', ClientInvitations::STAFF_PERMISSION]);
    signedIn($staff);
    $old = $this->w['owner'];
    app(Leavers::class)->markAsStaff($old, $staff);
    $new = app(ClientInvitations::class)->inviteMainAdmin($this->w['contract'], 'New Admin', 'new-admin@example.test', $this->w['main']->id, $staff);
    $before = DB::table('contract_user')->where('id', $old->id)->first();
    $check = fn (Membership $person) => (fn () => $this->assertMayReactivate($person))->call(app(ClientAccess::class), $person);

    // The guard sits under setActive, which a client admin can't reach for a main admin (they never see one).
    expect(fn () => $check($old->fresh()))->toThrow(ClientAccessRefused::class, 'new main admin')
        ->and(fn () => $check($new->fresh()))->not->toThrow(ClientAccessRefused::class)
        ->and(DB::table('contract_user')->where('id', $old->id)->first())->toEqual($before);
});

it('refuses to reactivate a person whose account is deactivated', function () {
    actAs($this->w['owner']);
    app(ClientAccess::class)->setActive($this->w['eastUser'], false, $this->w['owner']);
    DB::table('accounts')->where('id', $this->w['east']->id)->update(['deleted_at' => now()]);
    $before = DB::table('contract_user')->where('id', $this->w['eastUser']->id)->first();

    // setActive stops at "can't see" for a person under a deactivated account; the guard under it says why.
    $person = $this->w['eastUser'];
    $guard = fn () => (fn () => $this->assertMayReactivate(Membership::query()->findOrFail($person->id)))->call(app(ClientAccess::class));

    expect(fn () => app(ClientAccess::class)->setActive($this->w['eastUser'], true, $this->w['owner']))->toThrow(AuthorizationException::class)
        ->and($guard)->toThrow(ClientAccessRefused::class, 'account is deactivated')
        ->and(DB::table('contract_user')->where('id', $this->w['eastUser']->id)->first())->toEqual($before);

    DB::table('accounts')->where('id', $this->w['east']->id)->update(['deleted_at' => null]);
    expect($guard)->not->toThrow(ClientAccessRefused::class);
    app(ClientAccess::class)->setActive($this->w['eastUser'], true, $this->w['owner']);
    expect(Membership::query()->find($this->w['eastUser']->id)->isActive())->toBeTrue();
});

it('can’t deactivate a main admin through setActive at all (so the alert under it is only a safety net), and sends no alert', function () {
    // visibleTo never lists a main admin, so lockActorAndTarget refuses before setActive reaches MainAdminAlert.
    grantClientPermissions($this->w['branchAdminRole'], [ClientPermissions::DEACTIVATE_PEOPLE]);
    DB::table('contract_user')->where('id', $this->w['owner']->id)->update(['is_main_admin' => false, 'client_role_id' => $this->w['branchAdminRole']->id]);
    DB::table('contract_user')->where('id', $this->w['eastAdmin']->id)->update(['is_main_admin' => true]);
    actAs($this->w['owner']);

    expect(fn () => app(ClientAccess::class)->setActive($this->w['eastAdmin']->fresh(), false, $this->w['owner']->fresh()))->toThrow(AuthorizationException::class)
        ->and(($this->activeMainAdmins)($this->w['contract']->id))->toBe(1);
    Notification::assertSentOnDemandTimes(SystemAlert::class, 0);
});

it('does not alert when deactivating someone who is not a main admin through setActive', function () {
    grantClientPermissions($this->w['branchAdminRole'], [ClientPermissions::DEACTIVATE_PEOPLE]);
    actAs($this->w['eastAdmin']);

    app(ClientAccess::class)->setActive($this->w['eastUser']->fresh(), false, $this->w['eastAdmin']->fresh());

    Notification::assertSentOnDemandTimes(SystemAlert::class, 0);
});

describe('the guards under setActive, through its public entry', function () {
    // The tree never shows a main admin to a client person, so setActive's guards are defence in depth. To reach
    // them, the locked row is read as a main admin through a `retrieved` listener (the visibility query reads the
    // database, which still says no), as if the row had changed under the lock. The listener leaves is_main_admin
    // dirty on the model, so a save() could write it to the database. These tests only reach guards that refuse
    // before any save, and they rely on that. setActive must still hold the line.
    $readAsMainAdmin = function (int $id): void {
        Event::listen('eloquent.retrieved: '.Membership::class, function (Membership $model) use ($id): void {
            if ($model->getKey() === $id) {
                $model->is_main_admin = true;
            }
        });
    };

    it('refuses, in setActive, to reactivate a main admin beside another active one', function () use ($readAsMainAdmin) {
        grantClientPermissions($this->w['branchAdminRole'], [ClientPermissions::DEACTIVATE_PEOPLE]);
        actAs($this->w['owner']);
        app(ClientAccess::class)->setActive($this->w['eastUser'], false, $this->w['owner']);
        $readAsMainAdmin($this->w['eastUser']->id);

        expect(fn () => app(ClientAccess::class)->setActive(Membership::query()->findOrFail($this->w['eastUser']->id), true, $this->w['owner']->fresh()))
            ->toThrow(ClientAccessRefused::class, 'new main admin')
            ->and(DB::table('contract_user')->where('id', $this->w['eastUser']->id)->value('deactivated_at'))->not->toBeNull();
    });

    it('alerts the super admin, in setActive, when the last main admin is deactivated', function () use ($readAsMainAdmin) {
        grantClientPermissions($this->w['branchAdminRole'], [ClientPermissions::DEACTIVATE_PEOPLE]);
        DB::table('contract_user')->where('id', $this->w['owner']->id)->update(['is_main_admin' => false, 'client_role_id' => $this->w['branchAdminRole']->id]);
        actAs($this->w['owner']);
        $readAsMainAdmin($this->w['eastUser']->id);

        app(ClientAccess::class)->setActive($this->w['eastUser']->fresh(), false, $this->w['owner']->fresh());

        Notification::assertSentOnDemandTimes(SystemAlert::class, 1);
    });
});
