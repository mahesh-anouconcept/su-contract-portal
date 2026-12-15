<?php

use App\Auth\ClientMembership;
use App\Auth\RestoreGrants;
use App\Auth\StaffPermissions;
use App\Auth\StepUp;
use App\ContractEngine\AccountsRefused;
use App\ContractEngine\PersonAddresses;
use App\Enums\ContractStatus;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductVariant;
use App\Models\Account;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Concerns\RefusesDeletion;
use App\Models\Contract;
use App\Models\Contracts\MoneyRecord;
use App\Models\Membership;
use App\Models\PersonAddress;
use App\Models\User;
use App\Models\UserInvitation;
use App\Restore\RecycleBin;
use App\Restore\RestoreRefused;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Language;
use Lunar\Models\ProductVariant;

beforeEach(function () {
    $this->bin = app(RecycleBin::class);
    $this->a = clientWorld();
    $this->b = clientWorld();
    app(ContractContext::class)->clear();
    $this->admin = superAdmin();
    $this->actingAs($this->admin, 'staff');
});

/** Confirms a fresh staff code for one action on one record. $steps picks the 30-second window (a code works once). */
function staffCode(Staff $by, string $action, Model $record, int $steps = 0): void
{
    test()->travel($steps * 30)->seconds();
    expect(app(StepUp::class)->confirm('staff', $action, RecycleBin::target($record), totp($by)))->toBeTrue();
}

function clientCode(Membership $by, string $action, Model $record, int $steps = 0): void
{
    $user = User::query()->findOrFail($by->user_id);
    test()->travel($steps * 30)->seconds();
    expect(app(StepUp::class)->confirm('web', $action, RecycleBin::target($record), totp($user)))->toBeTrue();
}

/** Deletes a record inside its contract and returns it. */
function trash(array $world, Model $record): Model
{
    inContract($world['contract'], fn () => $record->delete());

    return $record;
}

function restorerWith(array $world): Membership
{
    $owner = inContract($world['contract'], function () use ($world) {
        $owner = $world['owner']->fresh();
        $owner->forceFill(['can_restore' => true])->save();

        return $owner->fresh();
    });

    return actAs($owner);
}

function restoredFromStaff(Contract $contract, string $class, int $id): ?Model
{
    return inContract($contract, fn () => $class::query()->find($id));
}

it('soft deletes each client-owned record, keeps the row and audits the delete', function () {
    $w = $this->a;
    $records = [$w['east'], $w['userRole'], $w['eastUser'], $w['owner']];

    foreach ($records as $record) {
        trash($w, $record);
        expect(inContract($w['contract'], fn () => $record::query()->find($record->id)))->toBeNull()
            ->and(inContract($w['contract'], fn () => $record::onlyTrashed()->find($record->id)))->not->toBeNull();

        inContract($w['contract'], function () use ($record) {
            expect($record->audits()->where('event', 'deleted')->count())->toBe(1);
        });
    }

    // A deleted person can no longer sign in.
    expect(ClientMembership::of(User::query()->findOrFail($w['eastUser']->user_id)))->toBeNull();
});

it('lets a super admin restore any contract’s record with a code for that record, and audits it', function (string $who) {
    $w = $this->{$who};
    $account = trash($w, $w['east']);
    staffCode($this->admin, 'restore', $account);

    $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin);

    expect(restoredFromStaff($w['contract'], Account::class, $account->id))->not->toBeNull()
        ->and(app(ContractContext::class)->has())->toBeFalse();

    $row = DB::table('audits')->where('auditable_type', $account->getMorphClass())->where('auditable_id', $account->id)->where('event', 'restored')->first();

    expect($row)->not->toBeNull()
        ->and(array_keys(json_decode($row->old_values, true)))->toBe(['deleted_at'])
        ->and(json_decode($row->old_values, true)['deleted_at'])->not->toBeNull()
        ->and(json_decode($row->new_values, true))->toBe(['deleted_at' => null])
        ->and((int) $row->user_id)->toBe($this->admin->id);
})->with(['contract A' => 'a', 'contract B' => 'b']);

it('records the before values of every field a restore changes, for a person and an invitation', function () {
    $w = $this->a;
    inContract($w['contract'], fn () => $w['owner']->forceFill(['can_restore' => true])->save());
    $person = trash($w, inContract($w['contract'], fn () => $w['owner']->fresh()));
    staffCode($this->admin, 'restore', $person);
    $this->bin->restoreAsStaff(Membership::class, $person->id, $this->admin);

    $row = DB::table('audits')->where('auditable_type', $person->getMorphClass())->where('auditable_id', $person->id)->where('event', 'restored')->first();
    $old = json_decode($row->old_values, true);
    $new = json_decode($row->new_values, true);

    expect(array_keys($old))->toEqualCanonicalizing(['deleted_at', 'deactivated_at', 'can_restore'])
        ->and($old['deleted_at'])->not->toBeNull()
        ->and($old['deactivated_at'])->toBeNull()
        ->and($old['can_restore'])->toBeIn([true, 1, '1'])
        ->and($new['deleted_at'])->toBeNull()
        ->and($new['deactivated_at'])->not->toBeNull()
        ->and($new['can_restore'])->toBeIn([false, 0, '0']);
});

it('refuses a restore, a preview and a rebuild in an archived or ended contract', function (ContractStatus $status, string $message) {
    $w = $this->a;
    $account = trash($w, $w['east']);
    DB::table('contracts')->where('id', $w['contract']->id)->update(['status' => $status->value]);
    staffCode($this->admin, 'restore', $account);

    expect(fn () => $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin))->toThrow(RestoreRefused::class, $message)
        ->and(fn () => $this->bin->previewRebuild(Account::class, $account->id, now()->subMinute(), $this->admin))->toThrow(RestoreRefused::class, $message)
        ->and(fn () => $this->bin->rebuildFromAudit(Account::class, $account->id, now()->subMinute(), $this->admin))->toThrow(RestoreRefused::class, $message);

    // The code was not spent: once the contract is open again, the same code restores.
    DB::table('contracts')->where('id', $w['contract']->id)->update(['status' => 'live']);
    $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin);
    expect(restoredFromStaff($w['contract'], Account::class, $account->id))->not->toBeNull();
})->with([
    'archived' => [ContractStatus::Archived, 'Restore the archive first'],
    'ended' => [ContractStatus::Ended, 'has ended'],
]);

it('lets staff holding an audited restore grant restore, and refuses staff without one', function () {
    $w = $this->a;
    $account = trash($w, $w['east']);
    $granted = staffMember();
    stepUp($this->admin, RestoreGrants::STEP_UP_GRANT, $granted->id);
    app(RestoreGrants::class)->grant($granted, $this->admin);

    $nobody = staffMember();
    $powerful = staffWith(StaffPermissions::names());

    foreach ([$nobody, $powerful] as $refused) {
        $this->actingAs($refused, 'staff');
        staffCode($refused, 'restore', $account);
        expect(fn () => $this->bin->restoreAsStaff(Account::class, $account->id, $refused))->toThrow(RestoreRefused::class, 'allowed');
    }

    $this->actingAs($granted, 'staff');
    staffCode($granted, 'restore', $account);
    $this->bin->restoreAsStaff(Account::class, $account->id, $granted);

    expect(restoredFromStaff($w['contract'], Account::class, $account->id))->not->toBeNull();
});

it('refuses a staff restore for someone who is not the signed-in staff member', function () {
    $w = $this->a;
    $account = trash($w, $w['east']);
    $other = superAdmin();
    asStaff($other, fn () => staffCode($other, 'restore', $account));

    expect(fn () => $this->bin->restoreAsStaff(Account::class, $account->id, $other))->toThrow(RestoreRefused::class);
});

it('refuses a restore with no code, a wrong code, a used code and a stale code', function () {
    $w = $this->a;
    $account = trash($w, $w['east']);

    expect(fn () => $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin))->toThrow(RestoreRefused::class, 'fresh code')
        ->and(app(StepUp::class)->confirm('staff', 'restore', RecycleBin::target($account), '000000'))->toBeFalse()
        ->and(fn () => $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin))->toThrow(RestoreRefused::class, 'fresh code');

    staffCode($this->admin, 'restore', $account);
    $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin);
    trash($w, restoredFromStaff($w['contract'], Account::class, $account->id));

    // The code was used once: the same grant can't restore it again.
    expect(fn () => $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin))->toThrow(RestoreRefused::class, 'fresh code');

    // A stale code: confirmed, then past its 5 minutes.
    staffCode($this->admin, 'restore', $account, steps: 2);
    $this->travel(6)->minutes();
    expect(fn () => $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin))->toThrow(RestoreRefused::class, 'fresh code');
});

it('binds a code to its record type, its record and its action', function () {
    $w = $this->a;
    // An account and a role that share one id: a code for the account is no use for the role.
    $account = trash($w, $w['east']);
    $role = trash($w, $w['userRole']);
    $otherAccount = trash($w, $w['west']);

    staffCode($this->admin, 'restore', $account);
    expect(fn () => $this->bin->restoreAsStaff(ClientRole::class, $role->id, $this->admin))->toThrow(RestoreRefused::class, 'fresh code')
        ->and(fn () => $this->bin->restoreAsStaff(Account::class, $otherAccount->id, $this->admin))->toThrow(RestoreRefused::class, 'fresh code');

    // A code for another action is no use for a restore.
    staffCode($this->admin, 'rebuild-audit', $otherAccount, steps: 1);
    staffCode($this->admin, 'delete-contract', $otherAccount, steps: 2);
    expect(fn () => $this->bin->restoreAsStaff(Account::class, $otherAccount->id, $this->admin))->toThrow(RestoreRefused::class, 'fresh code');

    // The type is checked against the list, never trusted.
    expect(fn () => $this->bin->restoreAsStaff(User::class, 1, $this->admin))->toThrow(RestoreRefused::class, 'can’t be restored');
});

it('lets a contract’s main admin with the restore flag restore in their own contract, and nobody else', function () {
    $w = $this->a;
    $account = trash($w, $w['east']);
    $person = trash($w, $w['westUser']);
    $role = trash($w, $w['userRole']);

    // Main admin without the flag, branch admins and users: refused.
    foreach (['owner', 'eastAdmin', 'westAdmin', 'eastUser'] as $step => $who) {
        $m = actAs($w[$who]);
        inContract($w['contract'], function () use ($m, $account, $step) {
            clientCode($m, 'restore', $account, steps: $step + 1);
            expect(fn () => $this->bin->restoreAsClient(Account::class, $account->id, $m))->toThrow(RestoreRefused::class, 'aren’t allowed');
        });
    }

    $owner = restorerWith($w);
    inContract($w['contract'], function () use ($owner, $account, $role) {
        clientCode($owner, 'restore', $account, steps: 6);
        $this->bin->restoreAsClient(Account::class, $account->id, $owner);
        clientCode($owner, 'restore', $role, steps: 7);
        $this->bin->restoreAsClient(ClientRole::class, $role->id, $owner);

        expect(Account::query()->find($account->id))->not->toBeNull()
            ->and(ClientRole::query()->find($role->id))->not->toBeNull();
    });
});

it('refuses a deactivated or flagless main admin, and a main admin of another contract, by id', function () {
    $w = $this->a;
    $account = trash($w, $w['east']);
    $theirs = trash($this->b, $this->b['east']);
    $ours = trash($w, $w['west']);
    $owner = restorerWith($w);

    // Contract B's main admin, even with the flag, cannot touch contract A's records.
    $other = restorerWith($this->b);
    inContract($this->b['contract'], function () use ($other, $account, $theirs) {
        clientCode($other, 'restore', $account);
        expect(fn () => $this->bin->restoreAsClient(Account::class, $account->id, $other))->toThrow(RestoreRefused::class, 'isn’t in the recycle bin')
            ->and(Account::onlyTrashed()->find($account->id))->toBeNull()
            ->and(Account::onlyTrashed()->find($theirs->id))->not->toBeNull();
    });

    // Contract A's main admin signed in cannot use B's membership as the actor.
    actAs($owner);
    inContract($w['contract'], function () use ($other, $account) {
        expect(fn () => $this->bin->restoreAsClient(Account::class, $account->id, $other))->toThrow(RestoreRefused::class, 'aren’t allowed');
    });

    // The flag is cleared: refused.
    inContract($w['contract'], fn () => $owner->fresh()->forceFill(['can_restore' => false])->save());
    actAs($owner);
    inContract($w['contract'], function () use ($owner, $ours) {
        clientCode($owner, 'restore', $ours, steps: 1);
        expect(fn () => $this->bin->restoreAsClient(Account::class, $ours->id, $owner))->toThrow(RestoreRefused::class, 'aren’t allowed');
    });

    // The record of contract B stays deleted; staff can still restore it (the context comes from the record).
    staffCode($this->admin, 'restore', $theirs);
    $this->bin->restoreAsStaff(Account::class, $theirs->id, $this->admin);
    expect(restoredFromStaff($this->b['contract'], Account::class, $theirs->id))->not->toBeNull();
});

it('refuses a client code made for another record or action, and a missing code', function () {
    $w = $this->a;
    $account = trash($w, $w['east']);
    $other = trash($w, $w['west']);
    $owner = restorerWith($w);

    inContract($w['contract'], function () use ($owner, $account, $other) {
        expect(fn () => $this->bin->restoreAsClient(Account::class, $account->id, $owner))->toThrow(RestoreRefused::class, 'fresh code');
        clientCode($owner, 'restore', $other);
        clientCode($owner, 'rebuild-audit', $account, steps: 1);
        expect(fn () => $this->bin->restoreAsClient(Account::class, $account->id, $owner))->toThrow(RestoreRefused::class, 'fresh code');
    });
});

it('keeps catalogue records staff only', function () {
    Language::query()->firstOr(fn () => Language::factory()->create(['code' => 'en', 'default' => true]));
    $variant = ProductVariant::factory()->create();
    $selection = inContract($this->a['contract'], fn () => catalogueSelection($variant));
    $product = inContract($this->a['contract'], fn () => ContractProduct::query()->where('product_id', $variant->product_id)->sole());
    trash($this->a, $selection);
    $owner = restorerWith($this->a);

    inContract($this->a['contract'], function () use ($owner, $selection) {
        clientCode($owner, 'restore', $selection);
        expect(fn () => $this->bin->restoreAsClient(ContractProductVariant::class, $selection->id, $owner))->toThrow(RestoreRefused::class, 'can’t be restored');
    });

    staffCode($this->admin, 'restore', $selection);
    $this->bin->restoreAsStaff(ContractProductVariant::class, $selection->id, $this->admin);
    expect(restoredFromStaff($this->a['contract'], ContractProductVariant::class, $selection->id))->not->toBeNull();

    // The variant link needs its product selection: with that deleted, the link stays deleted.
    trash($this->a, restoredFromStaff($this->a['contract'], ContractProductVariant::class, $selection->id));
    trash($this->a, $product);
    staffCode($this->admin, 'restore', $selection, steps: 1);
    expect(fn () => $this->bin->restoreAsStaff(ContractProductVariant::class, $selection->id, $this->admin))->toThrow(RestoreRefused::class, 'still deleted');
});

it('refuses to restore a record whose parent is still deleted, until the parent is back', function () {
    $w = $this->a;
    $person = trash($w, $w['eastUser']);
    $east = trash($w, $w['east']);

    staffCode($this->admin, 'restore', $person);
    expect(fn () => $this->bin->restoreAsStaff(Membership::class, $person->id, $this->admin))->toThrow(RestoreRefused::class, 'still deleted');

    staffCode($this->admin, 'restore', $east, steps: 1);
    $this->bin->restoreAsStaff(Account::class, $east->id, $this->admin);

    staffCode($this->admin, 'restore', $person, steps: 2);
    $this->bin->restoreAsStaff(Membership::class, $person->id, $this->admin);

    expect(restoredFromStaff($w['contract'], Membership::class, $person->id))->not->toBeNull();
});

it('refuses a child under a deleted role or deleted membership', function () {
    $w = $this->a;
    $person = trash($w, $w['eastUser']);
    trash($w, $w['userRole']);
    staffCode($this->admin, 'restore', $person);
    expect(fn () => $this->bin->restoreAsStaff(Membership::class, $person->id, $this->admin))->toThrow(RestoreRefused::class, 'still deleted');

    $invitation = inContract($w['contract'], function () use ($w) {
        $i = new UserInvitation;
        $i->forceFill(['membership_id' => $w['westUser']->id, 'token_hash' => str_repeat('a', 64), 'expires_at' => now()->addDay()])->save();

        return $i;
    });
    trash($w, $invitation);
    trash($w, $w['westUser']);
    staffCode($this->admin, 'restore', $invitation, steps: 1);
    expect(fn () => $this->bin->restoreAsStaff(UserInvitation::class, $invitation->id, $this->admin))->toThrow(RestoreRefused::class, 'still deleted');
});

it('brings a person back deactivated with the restore flag cleared and open invitations revoked', function () {
    $w = $this->a;
    $person = $w['eastAdmin'];
    $invitation = inContract($w['contract'], function () use ($person) {
        $i = new UserInvitation;
        $i->forceFill(['membership_id' => $person->id, 'token_hash' => str_repeat('b', 64), 'expires_at' => now()->addDay()])->save();

        return $i;
    });
    trash($w, $person);

    staffCode($this->admin, 'restore', $person);
    $this->bin->restoreAsStaff(Membership::class, $person->id, $this->admin);

    inContract($w['contract'], function () use ($person, $invitation) {
        $back = Membership::query()->findOrFail($person->id);
        expect($back->isActive())->toBeFalse()
            ->and($back->can_restore)->toBeFalse()
            ->and(UserInvitation::query()->findOrFail($invitation->id)->revoked_at)->not->toBeNull();
    });
});

it('brings a main admin back deactivated with the restore flag cleared, by staff only', function () {
    $w = $this->a;
    $owner = restorerWith($w);
    trash($w, $owner);

    // A client can't restore a main admin; here the main admin is the only one, so staff do it.
    staffCode($this->admin, 'restore', $owner);
    $this->bin->restoreAsStaff(Membership::class, $owner->id, $this->admin);

    inContract($w['contract'], function () use ($owner) {
        $back = Membership::query()->findOrFail($owner->id);
        expect($back->isActive())->toBeFalse()->and($back->can_restore)->toBeFalse()->and($back->is_main_admin)->toBeTrue();
    });
});

it('refuses a client restoring a person whose role is not below their level or outside the ceiling', function () {
    $w = $this->a;
    $owner = restorerWith($w);
    $person = trash($w, $w['eastAdmin']);

    // Lower the contract's ceiling below the role's permissions: the role no longer fits.
    setCeiling($w['contract'], ['order.own']);
    actAs($owner);

    inContract($w['contract']->fresh(), function () use ($owner, $person) {
        clientCode($owner, 'restore', $person);
        expect(fn () => $this->bin->restoreAsClient(Membership::class, $person->id, $owner))->toThrow(RestoreRefused::class, 'no longer allows');
    });
});

it('refuses a restore that would clash with a live record, and does not spend the code', function () {
    $w = $this->a;
    $role = trash($w, $w['userRole']);
    $live = inContract($w['contract'], fn () => ClientRole::factory()->create(['name' => 'user', 'level' => 11]));

    staffCode($this->admin, 'restore', $role);
    expect(fn () => $this->bin->restoreAsStaff(ClientRole::class, $role->id, $this->admin))->toThrow(RestoreRefused::class, 'clash')
        ->and(inContract($w['contract'], fn () => ClientRole::onlyTrashed()->find($role->id)))->not->toBeNull();

    // The same code still works once the clash is fixed.
    inContract($w['contract'], fn () => $live->fresh()->forceFill(['name' => 'Other'])->save());
    $this->bin->restoreAsStaff(ClientRole::class, $role->id, $this->admin);
    expect(inContract($w['contract'], fn () => ClientRole::query()->find($role->id)))->not->toBeNull();
});

it('refuses a rebuild that would clash with a live role name, and does not spend the code', function () {
    $w = $this->a;
    $role = $w['userRole'];
    $asOf = now()->addMinutes(5);
    $this->travelTo(now()->addMinutes(10));
    inContract($w['contract'], function () use ($role) {
        $role->fresh()->forceFill(['name' => 'Renamed'])->save();
        ClientRole::factory()->create(['name' => 'User', 'level' => 11]);
    });
    $this->travelTo(now()->addMinutes(20));

    staffCode($this->admin, 'rebuild-audit', $role);
    expect(fn () => $this->bin->rebuildFromAudit(ClientRole::class, $role->id, $asOf, $this->admin))->toThrow(RestoreRefused::class, 'clash');

    inContract($w['contract'], fn () => ClientRole::query()->where('name', 'User')->sole()->forceFill(['name' => 'Elsewhere'])->save());
    $this->bin->rebuildFromAudit(ClientRole::class, $role->id, $asOf, $this->admin);
    expect(inContract($w['contract'], fn () => ClientRole::query()->findOrFail($role->id)->name))->toBe('User');
});

it('refuses a restore of a record that is not deleted or does not exist', function () {
    $w = $this->a;
    staffCode($this->admin, 'restore', $w['east']);

    expect(fn () => $this->bin->restoreAsStaff(Account::class, $w['east']->id, $this->admin))->toThrow(RestoreRefused::class, 'isn’t in the recycle bin')
        ->and(fn () => $this->bin->restoreAsStaff(Account::class, 999999, $this->admin))->toThrow(RestoreRefused::class, 'isn’t in the recycle bin');
});

it('leaves the contract context as it was after a staff restore', function () {
    $w = $this->a;
    $account = trash($w, $w['east']);
    app(ContractContext::class)->set($this->b['contract']);
    staffCode($this->admin, 'restore', $account);
    $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin);

    expect(app(ContractContext::class)->id())->toBe($this->b['contract']->id);
});

it('rebuilds allow-listed fields from the audit, never the forbidden ones, and writes a new audit row', function () {
    $w = $this->a;
    $account = $w['east'];
    $this->travelTo(now()->addMinute());
    inContract($w['contract'], fn () => $account->fresh()->forceFill(['name' => 'East two'])->save());
    $asOf = now()->addSeconds(30);
    $this->travelTo(now()->addMinutes(2));
    inContract($w['contract'], fn () => $account->fresh()->forceFill(['name' => 'East three'])->save());

    // A forged audit row that tries to move the account and change who it belongs to.
    inContract($w['contract'], fn () => Audit::query()->create([
        'contract_id' => $w['contract']->id, 'event' => 'updated', 'auditable_type' => $account->getMorphClass(), 'auditable_id' => $account->id,
        'old_values' => [], 'new_values' => ['name' => 'East two', 'contract_id' => $this->b['contract']->id, 'parent_id' => $w['west']->id, 'id' => 9999],
    ]));
    $this->travelTo(now()->addMinutes(1));

    $preview = $this->bin->previewRebuild(Account::class, $account->id, Carbon::now()->subMinutes(1), $this->admin);
    expect(array_keys($preview))->toBe(['name']);

    staffCode($this->admin, 'rebuild-audit', $account);
    $before = Audit::query()->withoutGlobalScopes()->count();
    $changes = $this->bin->rebuildFromAudit(Account::class, $account->id, Carbon::now()->subMinutes(1), $this->admin);

    $fresh = inContract($w['contract'], fn () => Account::query()->findOrFail($account->id));
    expect(array_keys($changes))->toBe(['name'])
        ->and($fresh->name)->toBe('East two')
        ->and($fresh->contract_id)->toBe($w['contract']->id)
        ->and($fresh->parent_id)->toBe($w['main']->id)
        ->and(Audit::query()->withoutGlobalScopes()->count())->toBeGreaterThan($before);
});

it('refuses a rebuild with no code, with a code for another action or record, by a client, and with nothing to change', function () {
    $w = $this->a;
    $account = $w['east'];
    $other = $w['west'];
    $asOf = now()->addMinutes(5);
    $this->travelTo(now()->addMinutes(10));
    inContract($w['contract'], fn () => $account->fresh()->forceFill(['name' => 'Changed'])->save());
    $this->travelTo(now()->addMinutes(20));

    expect(fn () => $this->bin->rebuildFromAudit(Account::class, $account->id, now()->subYear(), $this->admin))->toThrow(RestoreRefused::class, 'no history')
        ->and(fn () => $this->bin->rebuildFromAudit(Account::class, $account->id, $asOf, $this->admin))->toThrow(RestoreRefused::class, 'fresh code');

    staffCode($this->admin, 'restore', $account);
    staffCode($this->admin, 'rebuild-audit', $other, steps: 1);
    expect(fn () => $this->bin->rebuildFromAudit(Account::class, $account->id, $asOf, $this->admin))->toThrow(RestoreRefused::class, 'fresh code');

    // Nothing differs when asking for the present.
    staffCode($this->admin, 'rebuild-audit', $account, steps: 2);
    expect(fn () => $this->bin->rebuildFromAudit(Account::class, $account->id, now(), $this->admin))->toThrow(RestoreRefused::class, 'already matches');

    // Not for people who can't restore.
    $nobody = staffMember();
    $this->actingAs($nobody, 'staff');
    expect(fn () => $this->bin->rebuildFromAudit(Account::class, $account->id, now(), $nobody))->toThrow(RestoreRefused::class, 'allowed');
});

it('refuses a rebuild when the old values break the record’s rules', function () {
    $w = $this->a;
    $account = $w['east'];
    inContract($w['contract'], fn () => Audit::query()->create([
        'contract_id' => $w['contract']->id, 'event' => 'updated', 'auditable_type' => $account->getMorphClass(), 'auditable_id' => $account->id,
        'old_values' => [], 'new_values' => ['name' => str_repeat('x', 300)],
    ]));

    expect(fn () => $this->bin->previewRebuild(Account::class, $account->id, now()->addMinute(), $this->admin))->toThrow(RestoreRefused::class, 'not valid');
});

it('changes nothing for people and invitations on a rebuild: no field of theirs is on the allow-list', function () {
    expect(Membership::rebuildable())->toBe([])
        ->and(UserInvitation::rebuildable())->toBe([])
        ->and(ClientRole::rebuildable())->toBe(['name'])
        ->and(Account::rebuildable())->toBe(['name']);

    foreach (RecycleBin::TYPES as $class) {
        expect(array_intersect($class::rebuildable(), ['contract_id', 'id', 'user_id', 'password', 'token_hash', 'is_main_admin', 'can_restore', 'deactivated_at', 'permissions', 'level', 'client_role_id', 'account_id', 'price', 'app_authentication_secret']))->toBe([]);
    }
});

it('archives a contract with a fresh code, ends client access, and restores its previous status with another', function () {
    $contract = $this->a['contract'];

    expect(fn () => $this->bin->archiveContract($contract, $this->admin))->toThrow(RestoreRefused::class, 'fresh code');

    // A restore code, or a code for another contract, does not archive.
    staffCode($this->admin, 'restore', $contract);
    staffCode($this->admin, 'delete-contract', $this->b['contract'], steps: 1);
    expect(fn () => $this->bin->archiveContract($contract, $this->admin))->toThrow(RestoreRefused::class, 'fresh code');

    staffCode($this->admin, 'delete-contract', $contract, steps: 2);
    $this->bin->archiveContract($contract, $this->admin);

    $archived = Contract::query()->findOrFail($contract->id);
    expect($archived->status)->toBe(ContractStatus::Archived)->and($archived->archived_from)->toBe('live')
        ->and(ClientMembership::openContractOf(User::query()->findOrFail($this->a['eastUser']->user_id)))->toBeNull()
        ->and(Contract::query()->findOrFail($this->b['contract']->id)->status)->toBe(ContractStatus::Live)
        ->and(fn () => $this->bin->archiveContract($contract, $this->admin))->toThrow(RestoreRefused::class, 'already archived');

    // The archive restore needs its own code and the right action.
    staffCode($this->admin, 'delete-contract', $contract, steps: 3);
    expect(fn () => $this->bin->restoreArchivedContract($contract, $this->admin))->toThrow(RestoreRefused::class, 'fresh code');

    staffCode($this->admin, 'restore-archive', $contract, steps: 4);
    $this->bin->restoreArchivedContract($contract, $this->admin);

    expect(Contract::query()->findOrFail($contract->id)->status)->toBe(ContractStatus::Live)
        ->and(Contract::query()->findOrFail($contract->id)->archived_at)->toBeNull()
        ->and(Audit::query()->withoutGlobalScopes()->where('auditable_type', $contract->getMorphClass())->where('auditable_id', $contract->id)->count())->toBeGreaterThanOrEqual(2);
});

it('lets only people who may restore archive or un-archive a contract', function () {
    $contract = $this->a['contract'];
    $nobody = staffMember();
    $this->actingAs($nobody, 'staff');
    staffCode($nobody, 'delete-contract', $contract);

    expect(fn () => $this->bin->archiveContract($contract, $nobody))->toThrow(RestoreRefused::class, 'allowed')
        ->and(fn () => $this->bin->restoreArchivedContract($contract, $nobody))->toThrow(RestoreRefused::class, 'allowed')
        ->and(Contract::query()->findOrFail($contract->id)->status)->toBe(ContractStatus::Live);
});

it('never hard-deletes a contract', function () {
    expect(fn () => $this->a['contract']->delete())->toThrow(LogicException::class, 'never deleted')
        ->and(Contract::query()->whereKey($this->a['contract']->id)->exists())->toBeTrue();
});

it('refuses to delete money and ledger rows, soft or hard', function () {
    $ledgerRow = new class extends Model implements MoneyRecord
    {
        use RefusesDeletion;

        protected $table = 'accounts';
    };
    $ledgerRow->exists = true;
    $ledgerRow->id = 1;

    expect(fn () => $ledgerRow->delete())->toThrow(LogicException::class, 'never deleted');
});

/** A saved address for the person, written straight to the table, in their own contract. */
function savedAddress(array $world, Membership $person, string $line, bool $default = false): PersonAddress
{
    return inContract($world['contract'], function () use ($person, $line, $default): PersonAddress {
        $row = new PersonAddress;
        $row->forceFill([
            'membership_id' => $person->id, 'label' => 'Home', 'recipient' => 'Sam Wearer', 'line_one' => $line,
            'suburb' => 'Parramatta', 'state' => 'NSW', 'postcode' => '2150', 'is_default' => $default,
        ])->save();

        return $row;
    });
}

/** The person deletes the address through the service (a soft delete that promotes the next default). */
function deleteAddress(array $world, PersonAddress $address): void
{
    $person = Membership::query()->withoutGlobalScopes()->findOrFail($address->membership_id);
    inContract($world['contract'], fn () => app(PersonAddresses::class)->delete($address, actAs($person)));
}

describe('saved addresses', function () {
    it('are soft deleted with an audit row, hidden everywhere, and restored by staff with a code', function () {
        $w = $this->a;
        $address = savedAddress($w, $w['eastUser'], '1 Kept Street', default: true);
        deleteAddress($w, $address);

        expect(inContract($w['contract'], fn () => PersonAddress::query()->find($address->id)))->toBeNull()
            ->and(inContract($w['contract'], fn () => PersonAddress::onlyTrashed()->find($address->id)))->not->toBeNull()
            ->and(DB::table('audits')->where('auditable_type', $address->getMorphClass())->where('auditable_id', $address->id)->where('event', 'deleted')->count())->toBe(1);

        staffCode($this->admin, 'restore', $address);
        $this->bin->restoreAsStaff(PersonAddress::class, $address->id, $this->admin);

        expect(restoredFromStaff($w['contract'], PersonAddress::class, $address->id))->not->toBeNull()
            ->and(DB::table('audits')->where('auditable_type', $address->getMorphClass())->where('auditable_id', $address->id)->where('event', 'restored')->count())->toBe(1);
    });

    it('never come back as a second default', function () {
        $w = $this->a;
        $first = savedAddress($w, $w['eastUser'], '1 First Street', default: true);
        $second = savedAddress($w, $w['eastUser'], '2 Second Street');
        deleteAddress($w, $first);

        // The oldest remaining address was promoted. The restored one returns as an ordinary address.
        staffCode($this->admin, 'restore', $first);
        $this->bin->restoreAsStaff(PersonAddress::class, $first->id, $this->admin);

        $defaults = inContract($w['contract'], fn () => PersonAddress::query()->where('membership_id', $w['eastUser']->id)->where('is_default', true)->pluck('id')->all());
        expect($defaults)->toBe([$second->id]);
    });

    it('make a restored only address the default again', function () {
        $w = $this->a;
        $only = savedAddress($w, $w['eastUser'], '1 Only Street', default: true);
        deleteAddress($w, $only);
        staffCode($this->admin, 'restore', $only);
        $this->bin->restoreAsStaff(PersonAddress::class, $only->id, $this->admin);

        expect(inContract($w['contract'], fn () => PersonAddress::query()->findOrFail($only->id)->is_default))->toBeTrue();
    });

    it('allow a new default after the old default was deleted (the unique key counts live rows)', function () {
        $w = $this->a;
        $old = savedAddress($w, $w['eastUser'], '1 Old Street', default: true);
        deleteAddress($w, $old);
        $new = savedAddress($w, $w['eastUser'], '2 New Street', default: true);

        expect(inContract($w['contract'], fn () => PersonAddress::query()->where('membership_id', $w['eastUser']->id)->where('is_default', true)->pluck('id')->all()))->toBe([$new->id]);
    });

    it('are refused a restore when the person is deleted, or already has the most addresses', function () {
        $w = $this->a;
        $address = savedAddress($w, $w['eastUser'], '1 Parent Street');
        deleteAddress($w, $address);
        trash($w, $w['eastUser']);

        staffCode($this->admin, 'restore', $address);
        expect(fn () => $this->bin->restoreAsStaff(PersonAddress::class, $address->id, $this->admin))->toThrow(RestoreRefused::class, 'still deleted');

        $other = $this->b;
        $full = savedAddress($other, $other['eastUser'], '0 Gone Street');
        deleteAddress($other, $full);

        foreach (range(1, PersonAddresses::MAX_PER_PERSON) as $i) {
            savedAddress($other, $other['eastUser'], "{$i} Full Street");
        }

        staffCode($this->admin, 'restore', $full, steps: 1);
        expect(fn () => $this->bin->restoreAsStaff(PersonAddress::class, $full->id, $this->admin))->toThrow(RestoreRefused::class, 'already has');
        expect(inContract($other['contract'], fn () => PersonAddress::query()->find($full->id)))->toBeNull();
    });

    it('stay staff only, and a client of another contract cannot restore them by id', function () {
        $w = $this->a;
        $address = savedAddress($w, $w['eastUser'], '1 Private Street');
        deleteAddress($w, $address);

        foreach ([$this->a, $this->b] as $step => $world) {
            $owner = restorerWith($world);
            inContract($world['contract'], function () use ($owner, $address, $step) {
                clientCode($owner, 'restore', $address, $step);

                expect(fn () => $this->bin->restoreAsClient(PersonAddress::class, $address->id, $owner))->toThrow(RestoreRefused::class, 'can’t be restored');
            });
        }

        expect(inContract($w['contract'], fn () => PersonAddress::query()->find($address->id)))->toBeNull();
    });
});

it('takes the contract row lock before the account row when restoring an account, not for other records', function () {
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (preg_match('/for (no key )?update/', $query->sql) === 1 && preg_match('/from "(\w+)"/', $query->sql, $table) === 1) {
            $locks[] = $table[1];
        }
    });

    $account = trash($this->a, $this->a['east']);
    $locks = [];
    staffCode($this->admin, 'restore', $account);
    $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin);

    $contractLock = array_search('contracts', $locks, true);
    $accountLock = array_search('accounts', $locks, true);
    expect($contractLock)->not->toBeFalse()->and($accountLock)->not->toBeFalse()
        ->and($contractLock)->toBeLessThan($accountLock);

    // A person restore does not need the contract row.
    $person = trash($this->a, $this->a['eastUser']);
    $locks = [];
    staffCode($this->admin, 'restore', $person, 1);
    $this->bin->restoreAsStaff(Membership::class, $person->id, $this->admin);
    expect($locks)->not->toContain('contracts');
});

describe('restoring an account respects the contract’s structure limits', function () {
    /** Trashes East, fills its place with a new branch, and caps branches at the count now live. */
    function fillPlaceOfTrashedBranch(array $w): Model
    {
        $account = trash($w, $w['east']);

        inContract($w['contract'], function () use ($w) {
            Account::factory()->create(['name' => 'Replacement', 'parent_id' => $w['main']->id]);
            setLimits(['max_branches' => Account::query()->whereNotNull('parent_id')->count()], publish: true);
        });

        return $account;
    }

    it('refuses a staff restore that would pass the branch limit', function () {
        $w = $this->a;
        $account = fillPlaceOfTrashedBranch($w);

        staffCode($this->admin, 'restore', $account, steps: 1);
        expect(fn () => $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin))->toThrow(AccountsRefused::class, 'branches');
        expect(Account::onlyTrashed()->withoutGlobalScopes()->find($account->id))->not->toBeNull();
    });

    it('refuses a client main admin restore that would pass the branch limit', function () {
        $w = $this->a;
        $account = fillPlaceOfTrashedBranch($w);
        $owner = restorerWith($w);

        inContract($w['contract'], function () use ($owner, $account) {
            clientCode($owner, 'restore', $account, steps: 1);
            expect(fn () => $this->bin->restoreAsClient(Account::class, $account->id, $owner))->toThrow(AccountsRefused::class, 'branches');
        });
    });

    it('restores when there is room', function () {
        $w = $this->a;
        $account = fillPlaceOfTrashedBranch($w);
        inContract($w['contract'], fn () => setLimits(['max_branches' => Account::query()->whereNotNull('parent_id')->count() + 1], publish: true));

        staffCode($this->admin, 'restore', $account, steps: 1);
        $this->bin->restoreAsStaff(Account::class, $account->id, $this->admin);

        expect(restoredFromStaff($w['contract'], Account::class, $account->id))->not->toBeNull();
    });

    it('refuses a restore that would sit below the last level', function () {
        $w = $this->a;
        $child = inContract($w['contract'], fn () => Account::factory()->create(['name' => 'Deep', 'parent_id' => $w['east']->id]));
        trash($w, $child);
        inContract($w['contract'], fn () => setLimits(['levels' => 2], publish: true));

        staffCode($this->admin, 'restore', $child, steps: 1);
        expect(fn () => $this->bin->restoreAsStaff(Account::class, $child->id, $this->admin))->toThrow(AccountsRefused::class, 'levels');
    });
});
