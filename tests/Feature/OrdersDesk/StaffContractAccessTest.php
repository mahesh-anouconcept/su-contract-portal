<?php

use App\Auth\StaffContractGrants;
use App\Auth\StaffContracts;
use App\Auth\StaffInvitations;
use App\Filament\Staff\Pages\StaffContractAccessPage;
use App\Models\Contract;
use App\Models\StaffContractAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

/*
 * Task 11A: which contracts a staff member may see. Limited by default, set only by the super admin.
 */

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Alpha']);
    $this->b = Contract::factory()->create(['name' => 'Bravo']);
    $this->c = Contract::factory()->create(['name' => 'Charlie']);
});

function visibleNames(Staff $staff): array
{
    return StaffContracts::query($staff)->orderBy('name')->pluck('name')->all();
}

describe('who sees which contracts', function () {
    it('limits new staff by default and shows them nothing until contracts are chosen', function () {
        $raw = Staff::factory()->make();
        $raw->forceFill(['activated_at' => now()])->save();

        expect((bool) DB::table('lunar_staff')->where('id', $raw->id)->value('contracts_limited'))->toBeTrue()
            ->and(visibleNames($raw->fresh()))->toBe([])
            ->and(visibleNames(limitedStaff(['ViewAny:OrderDetail'])))->toBe([]);
    });

    it('limits staff made through the real invitation path, who see no contracts', function () {
        $admin = signedIn(superAdmin());
        $role = roleWith(['ViewAny:OrderDetail']);

        $invited = app(StaffInvitations::class)->inviteNew('new.person@example.test', 'New', 'Person', [$role->id], $admin);
        $invited->forceFill(['activated_at' => now()])->save();

        expect((bool) DB::table('lunar_staff')->where('id', $invited->id)->value('contracts_limited'))->toBeTrue()
            ->and(visibleNames($invited->fresh()))->toBe([])
            ->and(StaffContracts::allows($invited->fresh(), $this->a->id))->toBeFalse();
    });

    it('treats a staff member with no contracts_limited value at all as limited', function () {
        $staff = new Staff;
        $staff->forceFill(['activated_at' => now()]);

        expect($staff->getAttribute('contracts_limited'))->toBeNull()
            ->and(StaffContracts::seesAll($staff))->toBeFalse()
            ->and(StaffContracts::ids($staff))->toBe([])
            ->and(StaffContracts::query($staff)->count())->toBe(0);
    });

    it('shows a limited person only their contracts, and refuses the others by id', function () {
        $staff = limitedStaff(['ViewAny:OrderDetail'], [$this->a, $this->c]);

        expect(visibleNames($staff))->toBe(['Alpha', 'Charlie'])
            ->and(StaffContracts::allows($staff, $this->a->id))->toBeTrue()
            ->and(StaffContracts::allows($staff, $this->b->id))->toBeFalse();

        signedIn($staff);
        expect(StaffContracts::find($this->b->id))->toBeNull()->and(StaffContracts::find($this->a->id)?->id)->toBe($this->a->id)
            ->and(StaffContracts::find('abc'))->toBeNull();
    });

    it('shows a super admin every contract, and a person set to all contracts too', function () {
        expect(visibleNames(superAdmin()))->toBe(['Alpha', 'Bravo', 'Charlie'])
            ->and(visibleNames(staffWith(['ViewAny:OrderDetail'], ['contracts_limited' => false])))->toBe(['Alpha', 'Bravo', 'Charlie']);
    });

    it('shows nothing to nobody, or to a deactivated person', function () {
        $staff = limitedStaff(['ViewAny:OrderDetail'], [$this->a]);
        $staff->forceFill(['deactivated_at' => now()])->save();

        expect(StaffContracts::query(null)->count())->toBe(0)->and(visibleNames($staff))->toBe([])
            ->and(StaffContracts::allows(null, $this->a->id))->toBeFalse();
    });
});

describe('changing access', function () {
    it('lets the super admin set the contracts, with audit rows for the flag and each contract', function () {
        $admin = signedIn(superAdmin());
        $staff = limitedStaff(['ViewAny:OrderDetail'], [$this->a]);

        app(StaffContractGrants::class)->set($staff, true, [$this->b->id, $this->c->id], $admin);

        expect(visibleNames($staff->fresh()))->toBe(['Bravo', 'Charlie'])
            ->and(DB::table('audits')->where('event', 'contract_access_changed')->count())->toBe(1);

        $row = json_decode((string) DB::table('audits')->where('event', 'contract_access_changed')->value('old_values'), true);
        $new = json_decode((string) DB::table('audits')->where('event', 'contract_access_changed')->value('new_values'), true);
        expect($row['contracts'])->toBe([$this->a->id])->and($new['contracts'])->toBe([$this->b->id, $this->c->id])
            ->and(DB::table('audits')->where('auditable_type', (new StaffContractAccess)->getMorphClass())->whereIn('event', ['created', 'deleted'])->count())->toBe(4);

        app(StaffContractGrants::class)->set($staff, false, [], $admin);
        expect(visibleNames($staff->fresh()))->toBe(['Alpha', 'Bravo', 'Charlie'])->and(StaffContractAccess::query()->count())->toBe(0);

        $before = DB::table('audits')->count();
        app(StaffContractGrants::class)->set($staff, false, [], $admin); // no change: no row
        expect(DB::table('audits')->count())->toBe($before);
    });

    it('refuses every other role, even one holding the permission, and a client user', function () {
        $target = limitedStaff(['ViewAny:OrderDetail']);
        $holder = signedIn(staffWith(['Update:StaffContractAccess', 'Update:Staff']));

        expect(fn () => app(StaffContractGrants::class)->set($target, true, [$this->a->id], $holder))->toThrow(AuthorizationException::class)
            ->and(StaffContractAccess::query()->count())->toBe(0);

        $w = clientWorld();
        actAs($w['owner']);
        expect(fn () => app(StaffContractGrants::class)->set($target, true, [$this->a->id], $holder))->toThrow(AuthorizationException::class);
    });

    it('refuses a super admin who is not the signed-in person, or changing their own access, or a missing contract', function () {
        $admin = superAdmin();
        $target = limitedStaff(['ViewAny:OrderDetail']);

        expect(fn () => app(StaffContractGrants::class)->set($target, true, [$this->a->id], $admin))->toThrow(AuthorizationException::class);

        signedIn($admin);
        expect(fn () => app(StaffContractGrants::class)->set($admin, false, [], $admin))->toThrow(Exception::class)
            ->and(fn () => app(StaffContractGrants::class)->set($target, true, [999_999], $admin))->toThrow(Exception::class)
            ->and(StaffContractAccess::query()->count())->toBe(0);
    });

    it('refuses a deactivated super admin', function () {
        $admin = superAdmin();
        $other = superAdmin();
        $target = limitedStaff([]);
        signedIn($admin);
        $admin->forceFill(['deactivated_at' => now()])->save();

        expect(fn () => app(StaffContractGrants::class)->set($target, true, [$this->a->id], $admin))->toThrow(AuthorizationException::class);
        expect($other)->not->toBeNull();
    });
});

describe('the access screen', function () {
    beforeEach(fn () => usePanel('lunar'));

    it('opens only for a super admin', function () {
        signedIn(superAdmin());
        $this->get('/admin/staff-contract-access')->assertOk();

        $this->flushSession();
        signedIn(staffWith(['Update:StaffContractAccess', 'ViewAny:Staff']));
        $this->get('/admin/staff-contract-access')->assertForbidden();

        $this->flushSession();
        signedIn(staffWith(['ViewAny:Staff']));
        $this->get('/admin/staff-contract-access')->assertForbidden();
    });

    it('sets a person’s contracts through the screen', function () {
        signedIn(superAdmin());
        $staff = limitedStaff(['ViewAny:OrderDetail']);

        Livewire::test(StaffContractAccessPage::class)
            ->callTableAction('setAccess', $staff, data: ['all' => false, 'contracts' => [$this->b->id]])
            ->assertNotified('Contract access changed');

        expect(visibleNames($staff->fresh()))->toBe(['Bravo']);
    });

    it('refuses a crafted call from anyone but a super admin', function () {
        $staff = limitedStaff(['ViewAny:OrderDetail']);
        signedIn(staffWith(['Update:StaffContractAccess']));

        Livewire::test(StaffContractAccessPage::class)->assertForbidden();
        expect(StaffContractAccess::query()->count())->toBe(0)->and((bool) $staff->fresh()->contracts_limited)->toBeTrue();
    });
});
