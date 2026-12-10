<?php

use App\Auth\RestoreGrants;
use App\Auth\StaffPermissions;
use App\Enums\ContractStatus;
use App\Filament\Client\Pages\RecycleBinPage as ClientBin;
use App\Filament\Staff\Pages\RecycleBinPage as StaffBin;
use App\Models\Account;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

beforeEach(function () {
    Notification::fake();
    $this->a = clientWorld();
    $this->b = clientWorld();
    app(ContractContext::class)->clear();
    inContract($this->a['contract'], fn () => $this->a['east']->delete());
    inContract($this->b['contract'], fn () => $this->b['east']->delete());
});

function gateStaff(): Staff
{
    $admin = superAdmin();
    $granted = staffMember();
    test()->actingAs($admin, 'staff');
    stepUp($admin, RestoreGrants::STEP_UP_GRANT, $granted->id);
    app(RestoreGrants::class)->grant($granted, $admin);

    return $granted;
}

function allowedOwner(array $world): Membership
{
    $owner = inContract($world['contract'], function () use ($world) {
        $owner = $world['owner']->fresh();
        $owner->forceFill(['can_restore' => true])->save();

        return $owner->fresh();
    });

    return $owner;
}

it('opens the staff recycle bin only to people who may restore', function () {
    usePanel('lunar');
    $granted = gateStaff();

    $this->actingAs(superAdmin(), 'staff');
    $this->get('/admin/recycle-bin')->assertOk()->assertSee('Recycle bin');

    $this->flushSession();
    $this->actingAs($granted, 'staff');
    $this->get('/admin/recycle-bin')->assertOk();

    foreach ([staffMember(), staffWith(StaffPermissions::names())] as $refused) {
        $this->flushSession();
        $this->actingAs($refused, 'staff');
        $this->get('/admin/recycle-bin')->assertForbidden();
    }
});

it('lists one contract’s deleted records for staff and restores with a fresh code', function () {
    usePanel('lunar');
    $admin = superAdmin();
    $this->actingAs($admin, 'staff');
    $theirs = inContract($this->b['contract'], fn () => Account::onlyTrashed()->sole());
    $ours = inContract($this->a['contract'], fn () => Account::onlyTrashed()->sole());

    $page = Livewire::test(StaffBin::class)
        ->filterTable('contract', $this->a['contract']->id)
        ->filterTable('kind', Account::class)
        ->assertCanSeeTableRecords([$ours])
        ->assertCanNotSeeTableRecords([$theirs])
        ->filterTable('contract', $this->b['contract']->id)
        ->assertCanSeeTableRecords([$theirs])
        ->assertCanNotSeeTableRecords([$ours]);

    // A wrong code restores nothing.
    $page->callTableAction('restore', $theirs, ['code' => '000000']);
    expect(inContract($this->b['contract'], fn () => Account::onlyTrashed()->find($theirs->id)))->not->toBeNull();

    $page->callTableAction('restore', $theirs, ['code' => totp($admin)]);
    expect(inContract($this->b['contract'], fn () => Account::onlyTrashed()->find($theirs->id)))->toBeNull()
        ->and(inContract($this->b['contract'], fn () => Account::query()->find($theirs->id)))->not->toBeNull()
        ->and(inContract($this->a['contract'], fn () => Account::onlyTrashed()->find($ours->id)))->not->toBeNull();
});

it('shows a granted staff member the bin but hides the restore action from someone without a grant', function () {
    usePanel('lunar');
    $granted = gateStaff();
    $theirs = inContract($this->a['contract'], fn () => Account::onlyTrashed()->sole());
    $this->actingAs($granted, 'staff');

    Livewire::test(StaffBin::class)->filterTable('contract', $this->a['contract']->id)->assertTableActionVisible('restore', $theirs);

    $this->actingAs(staffMember(), 'staff');
    Livewire::test(StaffBin::class)->assertForbidden();
});

it('archives and restores a contract from the staff screen, each with its own code', function () {
    usePanel('lunar');
    $admin = superAdmin();
    $this->actingAs($admin, 'staff');
    $contract = $this->a['contract'];

    $page = Livewire::test(StaffBin::class)
        ->callAction('archiveContract', ['contract_id' => $contract->id, 'code' => '000000']);
    expect(Contract::query()->findOrFail($contract->id)->status)->toBe(ContractStatus::Live);

    $page->callAction('archiveContract', ['contract_id' => $contract->id, 'code' => totp($admin)]);
    expect(Contract::query()->findOrFail($contract->id)->status)->toBe(ContractStatus::Archived);

    $page->callAction('restoreArchivedContract', ['contract_id' => $contract->id, 'code' => totp($admin, 1)]);
    expect(Contract::query()->findOrFail($contract->id)->status)->toBe(ContractStatus::Live);
});

it('rebuilds a field from the audit on the staff screen with a fresh code', function () {
    usePanel('lunar');
    $admin = superAdmin();
    $this->actingAs($admin, 'staff');
    $account = $this->a['west'];
    $asOf = now()->addMinutes(5)->utc()->format('Y-m-d H:i:s');
    $this->travelTo(now()->addMinutes(10));
    inContract($this->a['contract'], function () use ($account) {
        $account->fresh()->forceFill(['name' => 'Renamed'])->save();
        $account->fresh()->delete();
    });
    $this->travelTo(now()->addMinutes(20));
    // The audit option labels carry the exact times; pick the creation time.
    $creation = inContract($this->a['contract'], fn () => $account->audits()->where('event', 'created')->sole()->created_at->utc()->format('Y-m-d H:i:s'));
    $record = inContract($this->a['contract'], fn () => Account::onlyTrashed()->findOrFail($account->id));

    Livewire::test(StaffBin::class)
        ->filterTable('contract', $this->a['contract']->id)
        ->callTableAction('rebuild', $record, ['as_of' => $creation, 'code' => totp($admin)]);

    expect(inContract($this->a['contract'], fn () => Account::onlyTrashed()->findOrFail($account->id)->name))->toBe('West');
});

it('opens the client recycle bin only to the main admin allowed to restore', function () {
    usePanel('portal');
    $owner = allowedOwner($this->a);

    foreach (['eastAdmin', 'westUser'] as $who) {
        actAs($this->a[$who]);
        app(ContractContext::class)->clear();
        $this->get('/recycle-bin')->assertForbidden();
    }

    actAs($this->a['owner']); // the flag is not set on the signed-in copy: the database row decides
    app(ContractContext::class)->clear();
    $this->get('/recycle-bin')->assertOk();

    inContract($this->a['contract'], fn () => Membership::query()->findOrFail($owner->id)->forceFill(['can_restore' => false])->save());
    actAs($owner);
    app(ContractContext::class)->clear();
    $this->get('/recycle-bin')->assertForbidden();
});

it('lists only the client’s own contract and restores with a fresh code', function () {
    usePanel('portal');
    allowedOwner($this->a);
    $owner = actAs($this->a['owner']);
    $ours = inContract($this->a['contract'], fn () => Account::onlyTrashed()->sole());
    $theirs = inContract($this->b['contract'], fn () => Account::onlyTrashed()->sole());
    app(ContractContext::class)->set($this->a['contract']);

    $page = Livewire::test(ClientBin::class)
        ->assertCanSeeTableRecords([$ours])
        ->assertCanNotSeeTableRecords([$theirs]);

    $page->callTableAction('restore', $ours, ['code' => '000000']);
    expect(Account::onlyTrashed()->find($ours->id))->not->toBeNull();

    $user = User::query()->findOrFail($owner->user_id);
    $page->callTableAction('restore', $ours, ['code' => totp($user)]);
    expect(Account::onlyTrashed()->find($ours->id))->toBeNull()
        ->and(Account::query()->find($ours->id))->not->toBeNull()
        ->and(inContract($this->b['contract'], fn () => Account::onlyTrashed()->find($theirs->id)))->not->toBeNull();
});

it('refuses the client restore action to people without the restore flag', function () {
    usePanel('portal');
    $owner = actAs($this->a['owner']);
    $ours = inContract($this->a['contract'], fn () => Account::onlyTrashed()->sole());
    app(ContractContext::class)->set($this->a['contract']);

    Livewire::test(ClientBin::class)->assertForbidden();
    expect(inContract($this->a['contract'], fn () => Account::onlyTrashed()->find($ours->id)))->not->toBeNull();
});

it('lets only a super admin allow or stop a contract’s client restore, with a fresh code', function () {
    usePanel('lunar');
    $admin = superAdmin();
    $granted = gateStaff();
    $contract = $this->a['contract'];
    $flag = fn () => inContract($contract, fn () => Membership::query()->findOrFail($this->a['owner']->id)->can_restore);

    // Staff holding only a restore grant never see the button, and the server refuses it.
    $this->actingAs($granted, 'staff');
    Livewire::test(StaffBin::class)->assertActionHidden('clientRestore');
    assertHeaderActionRefused(StaffBin::class, 'clientRestore', ['contract_id' => $contract->id, 'allowed' => true, 'code' => '000000']);
    expect($flag())->toBeFalse();

    $this->actingAs($admin, 'staff');
    $page = Livewire::test(StaffBin::class)->callAction('clientRestore', ['contract_id' => $contract->id, 'allowed' => true, 'code' => '000000']);
    expect($flag())->toBeFalse();

    $page->callAction('clientRestore', ['contract_id' => $contract->id, 'allowed' => true, 'code' => totp($admin)]);
    expect($flag())->toBeTrue();

    $page->callAction('clientRestore', ['contract_id' => $contract->id, 'allowed' => false, 'code' => totp($admin, 1)]);
    expect($flag())->toBeFalse();
});
