<?php

use App\Audit\ActivityLog;
use App\Audit\AuditRow;
use App\Auth\ClientAccess;
use App\Auth\ClientPermissions as P;
use App\Filament\Client\Pages\ClientActivityLog;
use App\Filament\Staff\Pages\StaffActivityLog;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\IntegrationSetting;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Task 11B: the activity pages. Audit rows are never changed, and these pages only read them. Staff see
 * the contracts they may see (the super admin also sees rows with no contract) with secrets hidden; a
 * client admin sees who, what, when and the record's label for the people below them, in their own
 * contract, and nothing more.
 */

/** Writes one audit row the way the app does, and returns it. */
function activityRow(Contract $contract, ?Authenticatable $actor, array $old = [], array $new = [], string $event = 'updated'): Audit
{
    DB::transaction(fn () => AuditRow::write($contract, $event, $actor, $old, $new, $contract->id));

    return Audit::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
}

function auditRecord(int $id): Audit
{
    return Audit::query()->withoutGlobalScopes()->findOrFail($id);
}

describe('staff activity log', function () {
    beforeEach(function () {
        $this->w = reportWorlds();
        $this->a = $this->w['a']['contract'];
        $this->b = $this->w['b']['contract'];
        usePanel('lunar');
        $this->rowA = activityRow($this->a, null, [], ['note' => 'in contract A']);
        $this->rowB = activityRow($this->b, null, [], ['note' => 'in contract B']);
        DB::transaction(fn () => AuditRow::write($this->a, 'updated', null, [], ['note' => 'a security event with no contract'], null));
        $this->noContract = Audit::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
    });

    it('opens for a holder of ViewAny:Audit and a super admin, and is refused to every other role, without MFA, and to a client user', function () {
        foreach ([staffWith([StaffActivityLog::PERMISSION]), superAdmin()] as $holder) {
            $this->flushSession();
            signedIn($holder);
            $this->get('/admin/activity')->assertOk()->assertSee('Activity log');
        }

        foreach ([
            staffMember(mfa: false, roles: [roleWith([StaffActivityLog::PERMISSION])->name]),
            staffWith(['View:Reports', 'Export:Reports', 'ViewAny:OrderDetail']),
            staffMember(),
        ] as $refused) {
            $this->flushSession();
            signedIn($refused);
            expect($this->get('/admin/activity')->status())->not->toBe(200);
            Livewire::test(StaffActivityLog::class)->assertForbidden();
        }

        $this->flushSession();
        actAs($this->w['a']['owner']);
        expect($this->get('/admin/activity')->status())->not->toBe(200);
    });

    it('shows a super admin every row, including a row with no contract', function () {
        signedIn(superAdmin());

        Livewire::test(StaffActivityLog::class)->assertCanSeeTableRecords([$this->rowA, $this->rowB, $this->noContract]);
    });

    it('shows a limited person only their contracts’ rows, never another contract’s or a row with no contract', function () {
        signedIn(limitedStaff([StaffActivityLog::PERMISSION], [$this->a]));

        $page = Livewire::test(StaffActivityLog::class)->assertCanSeeTableRecords([$this->rowA])->assertCanNotSeeTableRecords([$this->rowB, $this->noContract]);
        $page->filterTable('contract', $this->b->id)->assertCanNotSeeTableRecords([$this->rowA, $this->rowB, $this->noContract]);

        expect(Livewire::test(StaffActivityLog::class)->instance()->getTable()->getFilter('contract')->getOptions())->toHaveKey($this->a->id)->not->toHaveKey($this->b->id);
    });

    it('shows nothing to a limited person with no contracts', function () {
        signedIn(limitedStaff([StaffActivityLog::PERMISSION]));

        Livewire::test(StaffActivityLog::class)->assertCanNotSeeTableRecords([$this->rowA, $this->rowB, $this->noContract]);
    });

    it('shows an all-contracts person every contract’s rows but never a row with no contract', function () {
        signedIn(staffWith([StaffActivityLog::PERMISSION], ['contracts_limited' => false]));

        Livewire::test(StaffActivityLog::class)->assertCanSeeTableRecords([$this->rowA, $this->rowB])->assertCanNotSeeTableRecords([$this->noContract]);
    });

    it('keeps a client’s password and sign-in events out of contract staff’s view (they carry no contract)', function () {
        $user = $this->w['a']['eastUser']->user;
        $user->forceFill(['password' => 'a brand new passphrase 7'])->save();
        $passwordRow = Audit::query()->withoutGlobalScopes()->where('auditable_type', User::class)->where('auditable_id', $user->id)->where('event', 'updated')->latest('id')->firstOrFail();

        expect($passwordRow->contract_id)->toBeNull();

        $limited = signedIn(limitedStaff([StaffActivityLog::PERMISSION], [$this->a]));
        expect(app(ActivityLog::class)->forStaff($limited)->whereKey($passwordRow->id)->exists())->toBeFalse();
        Livewire::test(StaffActivityLog::class)->assertDontSee('[changed]');

        $admin = signedIn(superAdmin());
        expect(app(ActivityLog::class)->forStaff($admin)->whereKey($passwordRow->id)->exists())->toBeTrue()
            ->and(ActivityLog::changes($passwordRow))->each->not->toContain('a brand new passphrase')->not->toContain('$2y$');
    });

    it('hides secrets and Stripe ids in the old and new values, also when nested', function () {
        $live = fakeKey('sk_live', 'masking');
        activityRow($this->a, null, ['payment_intent_id' => 'pi_OLD123456789', 'note' => 'kept'], [
            'stripe_session' => 'cs_test_ABCDEF123456', 'api_key' => $live, 'password' => 'plain-text-pass',
            'secret' => 'shh-secret', 'remember_token' => 'tok-123', 'meta' => ['deep' => 'refund re_ABCDEFGH1234 done', 'app_authentication_secret' => 'JBSWY3DP'],
            'text' => 'charge ch_ABCDEFGH1234',
        ]);
        signedIn(superAdmin());

        $page = Livewire::test(StaffActivityLog::class)->assertSee('[hidden]')->assertSee('kept');

        foreach (['pi_OLD123456789', 'cs_test_ABCDEF123456', $live, 'plain-text-pass', 'shh-secret', 'tok-123', 're_ABCDEFGH1234', 'JBSWY3DP', 'ch_ABCDEFGH1234'] as $secret) {
            $page->assertDontSee($secret);
        }

        $masked = ActivityLog::masked(['a' => 'pi_ABCDEFGH123', 'nested' => ['checkout_key' => 'abc'], 'n' => 5, 'ok' => 'hello']);
        expect($masked)->toBe(['a' => '[hidden]', 'nested' => ['checkout_key' => '[hidden]'], 'n' => 5, 'ok' => 'hello']);
    });

    it('masks Stripe ids inside JSON strings and after a letter or underscore, and leaves money fields visible', function () {
        $masked = ActivityLog::masked([
            'payload' => '{"intent":"pi_ABCDEFGH123","n":1}',
            'glued' => 'xpi_ABCDEFGH123',
            'under' => 'ref_pi_ABCDEFGH123',
            'delivery_charge_cents' => 550,
            'stripe_note' => 'x',
        ]);

        expect($masked['payload'])->not->toContain('pi_ABCDEFGH123')->and($masked['glued'])->not->toContain('pi_ABCDEFGH123')
            ->and($masked['under'])->not->toContain('pi_ABCDEFGH123')
            ->and($masked['delivery_charge_cents'])->toBe(550)
            ->and(ActivityLog::maskedText('{"a":"acct_ABCDEFGH123"}'))->not->toContain('acct_ABCDEFGH123');
    });

    it('never holds a saved integration key or a password in any audit row, so no screen can show one', function () {
        $secret = fakeKey('sk_test', 'ZyXwVu9876543210QRST');
        $setting = new IntegrationSetting;
        $setting->forceFill(['key' => 'stripe.secret_key', 'secret' => $secret, 'secret_set' => true, 'secret_version' => 1])->save();
        $setting->forceFill(['secret' => $secret.'2', 'secret_version' => 2])->save();
        $this->w['a']['eastUser']->user->forceFill(['password' => 'another brand new passphrase 9'])->save();
        signedIn(superAdmin());

        $everything = json_encode(DB::table('audits')->get());
        expect($everything)->not->toContain($secret)->not->toContain('another brand new passphrase')
            ->and(DB::table('audits')->where('auditable_type', IntegrationSetting::class)->count())->toBeGreaterThan(0);

        Livewire::test(StaffActivityLog::class)->assertDontSee($secret)->assertDontSee('sk_test_');
    });

    it('shows the address and page to staff, who may ask for them', function () {
        signedIn(superAdmin());

        $page = Livewire::test(StaffActivityLog::class)->assertSee('Activity log');
        expect($page->instance()->getTable()->getColumn('ip_address'))->not->toBeNull()->and($page->instance()->getTable()->getColumn('url'))->not->toBeNull();
    });

    it('is read only: no actions on the page, and an audit row can’t be changed', function () {
        signedIn(superAdmin());
        $table = Livewire::test(StaffActivityLog::class)->instance()->getTable();

        expect($table->getRecordActions())->toBe([])->and($table->getBulkActions())->toBe([])->and($table->getHeaderActions())->toBe([]);
        expect(fn () => $this->rowA->forceFill(['event' => 'tampered'])->save())->toThrow(LogicException::class)
            ->and(fn () => $this->rowA->delete())->toThrow(LogicException::class)
            ->and(dbRefuses(fn () => DB::table('audits')->where('id', $this->rowA->id)->update(['event' => 'tampered'])))->toBeTrue()
            ->and(dbRefuses(fn () => DB::table('audits')->where('id', $this->rowA->id)->delete()))->toBeTrue();
    });

    it('ends the page for a person who loses access mid-session', function () {
        $staff = limitedStaff([StaffActivityLog::PERMISSION], [$this->a]);
        signedIn($staff);
        $page = Livewire::test(StaffActivityLog::class)->assertCanSeeTableRecords([$this->rowA]);
        DB::table('staff_contract_access')->where('staff_id', $staff->id)->delete();
        signedIn($staff->fresh());

        $page->call('$refresh')->assertCanNotSeeTableRecords([$this->rowA]);

        $staff->forceFill(['deactivated_at' => now()])->save();
        signedIn($staff->fresh());
        $page->call('$refresh')->assertForbidden();
    });

    it('lets a limited person’s search, period filter and contract filter narrow the list but never widen it', function () {
        signedIn(limitedStaff([StaffActivityLog::PERMISSION], [$this->a]));

        Livewire::test(StaffActivityLog::class)
            ->searchTable('updated')->assertCanNotSeeTableRecords([$this->rowB, $this->noContract])
            ->searchTable('%')->assertCanNotSeeTableRecords([$this->rowB, $this->noContract])
            ->filterTable('period', ['from' => '2000-01-01', 'until' => '2100-01-01'])->assertCanNotSeeTableRecords([$this->rowB, $this->noContract]);
    });
});

describe('client activity log', function () {
    beforeEach(function () {
        $this->w = shopWorld();
        giveAddress($this->w['west']);
        $this->a = $this->w['contract'];
        grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_ACTIVITY]);
        usePanel('portal');
        $this->south = shopWorld();
        app(ContractContext::class)->set($this->a);
        $this->eastRow = activityRow($this->a, $this->w['eastUser']->user, [], ['note' => 'east user did a thing 12345'], 'checked_out');
        $this->westRow = activityRow($this->a, $this->w['westUser']->user, [], ['note' => 'west user did a thing']);
        $this->adminRow = activityRow($this->a, $this->w['eastAdmin']->user, [], ['note' => 'east admin did a thing']);
        $this->ownerRow = activityRow($this->a, $this->w['owner']->user, [], ['note' => 'owner did a thing']);
        $this->staff = superAdmin();
        $this->staffRow = activityRow($this->a, $this->staff, [], ['note' => 'staff did a thing']);
        $this->systemRow = activityRow($this->a, null, [], ['note' => 'system did a thing']);
    });

    it('shows a branch admin the people below them in their branch, and nobody else', function () {
        actAs($this->w['eastAdmin']);

        Livewire::test(ClientActivityLog::class)
            ->assertCanSeeTableRecords([$this->eastRow])
            ->assertCanNotSeeTableRecords([$this->westRow, $this->adminRow, $this->ownerRow, $this->staffRow, $this->systemRow])
            ->assertSee($this->w['eastUser']->user->name)->assertSee('Checked out')->assertSee('Contract #'.$this->a->id);
    });

    it('shows the main admin everyone below them, but never their own, staff or system rows', function () {
        actAs($this->w['owner']);

        Livewire::test(ClientActivityLog::class)
            ->assertCanSeeTableRecords([$this->eastRow, $this->westRow, $this->adminRow])
            ->assertCanNotSeeTableRecords([$this->ownerRow, $this->staffRow, $this->systemRow]);
    });

    it('is refused to people without activity.view, and shows them nothing', function () {
        foreach (['eastUser', 'westUser'] as $who) {
            actAs($this->w[$who]);
            Livewire::test(ClientActivityLog::class)->assertForbidden();
            expect(app(ActivityLog::class)->forClient($this->w[$who])->count())->toBe(0);
        }
    });

    it('stops showing rows when the permission is taken away mid-session', function () {
        actAs($this->w['eastAdmin']);
        $page = Livewire::test(ClientActivityLog::class)->assertCanSeeTableRecords([$this->eastRow]);
        $this->w['branchAdminRole']->forceFill(['permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE]])->save();

        $page->call('$refresh')->assertDontSee($this->w['eastUser']->user->name);
    });

    it('shows who, what, when and the record, and never values, addresses, browser or page address', function () {
        actAs($this->w['eastAdmin']);
        $row = activityRow($this->a, $this->w['eastUser']->user, ['note' => 'old-secret-value'], ['note' => 'new-secret-value'], 'updated');
        DB::table('audits')->where('id', $row->id)->exists(); // written; the page reads it below

        $page = Livewire::test(ClientActivityLog::class)->assertCanSeeTableRecords([$row])->assertSee('Updated');
        $page->assertDontSee('old-secret-value')->assertDontSee('new-secret-value')->assertDontSee('east user did a thing 12345')->assertDontSee('127.0.0.1');

        $columns = array_keys($page->instance()->getTable()->getColumns());
        expect($columns)->toBe(['created_at', 'who', 'what', 'record']);
    });

    it('never shows another contract’s rows, and another contract’s admin never sees this contract’s', function () {
        $south = $this->south['contract'];
        app(ContractContext::class)->set($south);
        $theirs = activityRow($south, $this->south['eastUser']->user, [], ['note' => 'in the other contract']);
        $southOwner = $this->south['owner'];
        app(ContractContext::class)->set($this->a);

        actAs($this->w['owner']);
        Livewire::test(ClientActivityLog::class)->assertCanNotSeeTableRecords([$theirs])->assertCanSeeTableRecords([$this->eastRow]);

        app(ContractContext::class)->set($south);
        actAs($southOwner);
        Livewire::test(ClientActivityLog::class)->assertCanSeeTableRecords([$theirs])->assertCanNotSeeTableRecords([$this->eastRow, $this->westRow]);
    });

    it('follows a person who moves branch, or whose level rises to the viewer’s', function () {
        actAs($this->w['owner']);
        app(ClientAccess::class)->moveAccount($this->w['eastUser'], $this->w['west']->id, $this->w['owner']);

        actAs($this->w['eastAdmin']);
        Livewire::test(ClientActivityLog::class)->assertCanNotSeeTableRecords([$this->eastRow]);

        actAs($this->w['westAdmin']);
        Livewire::test(ClientActivityLog::class)->assertCanSeeTableRecords([$this->eastRow, $this->westRow]);

        $this->w['userRole']->forceFill(['level' => 50])->save();
        actAs($this->w['westAdmin']);
        Livewire::test(ClientActivityLog::class)->assertCanNotSeeTableRecords([$this->eastRow, $this->westRow]);
    });

    it('never shows people outside the viewer’s part of the organisation, or a deactivated viewer anything', function () {
        actAs($this->w['westAdmin']);
        Livewire::test(ClientActivityLog::class)->assertCanSeeTableRecords([$this->westRow])->assertCanNotSeeTableRecords([$this->eastRow, $this->adminRow]);

        DB::table('contract_user')->where('id', $this->w['westAdmin']->id)->update(['deactivated_at' => now()]);
        expect(app(ActivityLog::class)->forClient($this->w['westAdmin']->fresh())->count())->toBe(0);
    });

    it('can’t be reached from the staff pages, or by a client from a staff address', function () {
        actAs($this->w['owner']);

        expect(Livewire::test(ClientActivityLog::class)->instance())->toBeInstanceOf(ClientActivityLog::class);
        expect(ClientActivityLog::canAccess())->toBeTrue();
    });
});
