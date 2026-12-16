<?php

use App\Auth\ClientPermissions;
use App\Filament\Client\Resources\People\Pages\ManagePeople;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Filament\Staff\Pages\PersonRecord;
use App\Models\Membership;
use App\People\PersonalData;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Task 11C screens: the client people list, the staff person page and the people directory.
 */

/** The staff person page for one membership. */
function personPage(int $membershipId)
{
    return Livewire::withQueryParams(['membership' => $membershipId])->test(PersonRecord::class);
}

/** The server refuses a header action on the person page even when a crafted request names it. */
function assertPersonActionRefused(int $membershipId, string $name, array $data = []): void
{
    $component = personPage($membershipId)->call('mountAction', $name);

    expect($component->instance()->mountedActions)->toBe([]);
    $component->set('mountedActions.0.data', $data)->call('callMountedAction');
    expect(session('filament.notifications'))->toBeNull();
}

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00', 'Australia/Sydney'));
    $this->w = leaverWorld();
    usePanel('portal');
});

describe('the client people list', function () {
    it('marks a person as a leaver after a confirm step that lists their orders and amounts', function () {
        $w = $this->w;
        $order = leaverOrder($w, $w['eastUser']);
        actAs($w['eastAdmin']);

        Livewire::test(ManagePeople::class)
            ->mountTableAction('markLeaver', $w['eastUser'])
            ->assertMountedActionModalSee(["order #{$order}", 'Waiting for approval', 'employer $22.00', 'card $11.00'])
            ->callMountedTableAction()
            ->assertNotified('Marked as leaver');

        expect(stateOf($order))->toBe('cancelled')->and(leaverRow($w['eastUser'])->left_on)->toBe('2026-12-14');
    });

    it('shows "Left dd/mm/yyyy", filters leavers, and hides Reactivate for them', function () {
        $w = $this->w;
        markAsClient($w['eastAdmin'], $w['eastUser']);
        $other = clientMember($w['east'], $w['userRole']);
        actAs($w['eastAdmin']);

        Livewire::test(ManagePeople::class)
            ->assertSee('Left 14/12/2026')
            ->assertTableActionHidden('reactivate', $w['eastUser'])
            ->assertTableActionHidden('markLeaver', $w['eastUser'])
            ->assertTableActionVisible('markLeaver', $other)
            ->filterTable('left')->assertCanSeeTableRecords([$w['eastUser']])->assertCanNotSeeTableRecords([$other]);
    });

    it('refuses the action for people you cannot see, for the main admin, for yourself and without the permission', function () {
        $w = $this->w;
        actAs($w['eastAdmin']);

        foreach ([$w['westUser'], $w['owner'], $w['eastAdmin']] as $target) {
            assertTableActionRefused(ManagePeople::class, 'markLeaver', $target);
        }

        $w['branchAdminRole']->forceFill(['permissions' => [ClientPermissions::VIEW_PEOPLE]])->save();
        actAs($w['eastAdmin']);
        assertTableActionRefused(ManagePeople::class, 'markLeaver', $w['eastUser']);

        expect(DB::table('contract_user')->whereNotNull('left_on')->count())->toBe(0);
    });

    it('cannot reach another contract’s person by id', function () {
        $a = $this->w;
        $b = leaverWorld();
        $orderB = leaverOrder($b, $b['eastUser']);
        app(ContractContext::class)->set($a['contract']);
        actAs($a['eastAdmin']);
        $before = leaverData();

        Livewire::test(ManagePeople::class)->assertCanNotSeeTableRecords([$b['eastUser']]);
        $component = Livewire::test(ManagePeople::class);

        try {
            $component->call('mountAction', 'markLeaver', [], ['table' => true, 'recordKey' => (string) $b['eastUser']->id]);
        } catch (Throwable) {
            // not found is a refusal too
        }

        expect($component->instance()->mountedActions)->toBe([])
            ->and(stateOf($orderB))->toBe('awaiting_approval')
            ->and(leaverData())->toBe($before);
    });
});

describe('the staff person page and directory', function () {
    beforeEach(function () {
        usePanel('lunar');
        $this->person = $this->w['eastUser'];
        app(ContractContext::class)->clear();
    });

    it('marks, shows the warehouse list, undoes, and removes personal data with a code, for the right staff', function () {
        app(ContractContext::class)->set($this->w['contract']);
        $order = leaverOrder($this->w, $this->person);
        forceState($order, 'sent_to_shipstation');
        $staff = signedIn(leaverStaff(['Leave:Membership', 'Erase:Membership', 'ViewAny:Membership']));
        app(ContractContext::class)->clear();

        personPage($this->person->id)->assertActionVisible('markLeaver')->assertActionHidden('undoLeaving')->assertActionHidden('removePersonalData')
            ->callAction('markLeaver')->assertNotified('Marked as leaver');
        expect(leaverRow($this->person)->left_by_type)->toBe('staff');

        personPage($this->person->id)->assertSee('Left 14/12/2026')->assertSee("Order #{$order}")->assertSee('Orders already with the warehouse')
            ->assertActionHidden('markLeaver')->assertActionVisible('undoLeaving')
            ->callAction('undoLeaving')->assertNotified('Leaving undone');
        expect(leaverRow($this->person)->left_on)->toBeNull();

        $this->travel(60)->seconds();
        markAsStaff($this->person, $staff);
        forceState($order, 'delivered');
        settleRefunds();
        app(ContractContext::class)->clear();
        $this->travel(60)->seconds();

        personPage($this->person->id)->callAction('removePersonalData', ['code' => '000000'])->assertNotified('Code not accepted');
        expect(leaverRow($this->person)->personal_data_removed_at)->toBeNull();

        $this->travel(60)->seconds();
        personPage($this->person->id)->callAction('removePersonalData', ['code' => totp($staff)])->assertNotified('Personal data removed');
        expect(leaverRow($this->person)->personal_data_removed_at)->not->toBeNull();
    });

    it('hides and refuses every action for staff without the permissions, and for staff without MFA', function () {
        signedIn(staffWith(['ViewAny:Membership', 'Cancel:Order']));

        foreach (['markLeaver', 'undoLeaving', 'removePersonalData'] as $name) {
            assertPersonActionRefused($this->person->id, $name, ['code' => '123456']);
        }

        expect(DB::table('contract_user')->whereNotNull('left_on')->count())->toBe(0);

        signedIn(staffMember(mfa: false, roles: [roleWith(['ViewAny:Membership', 'Leave:Membership'])->name]));
        expect($this->get("/admin/contracts/{$this->person->contract->slug}/people/{$this->person->id}")->status())->not->toBe(200);
    });

    it('returns 404 for limited staff and a person in a contract they cannot see', function () {
        $b = leaverWorld();
        app(ContractContext::class)->clear();
        signedIn(limitedStaff(['ViewAny:Membership', 'Leave:Membership'], []));

        $this->get("/admin/contracts/{$this->person->contract->slug}/people/{$this->person->id}")->assertNotFound();

        $this->flushSession();
        signedIn(limitedStaff(['ViewAny:Membership', 'Leave:Membership'], [$this->w['contract']]));
        $this->get("/admin/contracts/{$b['eastUser']->contract->slug}/people/{$b['eastUser']->id}")->assertNotFound();

        personPage($this->person->id)->callAction('markLeaver')->assertNotified('Marked as leaver');
        expect(leaverRow($b['eastUser'])->left_on)->toBeNull()->and(leaverRow($this->person)->left_on)->not->toBeNull();
    });

    it('shows the leaving date in the directory and filters leavers', function () {
        $other = $this->w['westUser'];
        app(ContractContext::class)->set($this->w['contract']);
        markAsClient($this->w['eastAdmin'], $this->person);
        app(ContractContext::class)->clear();
        signedIn(staffWith(['ViewAny:Membership']));

        Livewire::test(PeopleDirectory::class)->assertSee('Left 14/12/2026')
            ->filterTable('left')->assertCanSeeTableRecords([DB::table('contract_user')->where('id', $this->person->id)->first() ? Membership::query()->withoutGlobalScopes()->find($this->person->id) : null])
            ->assertCanNotSeeTableRecords([Membership::query()->withoutGlobalScopes()->find($other->id)]);
    });

    it('has a purge permission list that registers both permissions as action only', function () {
        expect(PersonalData::ERASE_PERMISSION)->toBe('Erase:Membership');
        $manifest = require base_path('app/Features/client-people.php');

        expect($manifest['action_only'])->toContain('Leave:Membership')->toContain('Erase:Membership');
    });
});
