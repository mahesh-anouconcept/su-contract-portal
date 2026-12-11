<?php

use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Filament\Staff\Pages\PersonRecord;
use App\Models\Membership;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Task 11A: the people directory and the person page. Same rules as the orders desk: only the
 * contracts the staff member may see, and 404 for anyone else's people.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    $this->personA = $this->w['a']['eastUser'];
    $this->personB = $this->w['b']['eastUser'];
    usePanel('lunar');
});

function memberRecord(int $id): Membership
{
    return Membership::query()->withoutGlobalScopes()->findOrFail($id);
}

describe('who may open it (both directions)', function () {
    it('opens for a holder of ViewAny:Membership and a super admin', function () {
        foreach ([staffWith(['ViewAny:Membership']), superAdmin()] as $allowed) {
            $this->flushSession();
            signedIn($allowed);
            $this->get('/admin/people-directory')->assertOk()->assertSee('People directory');
            $this->get("/admin/people-directory/person?membership={$this->personA->id}")->assertOk();
        }
    });

    it('is refused to the same permission without an authenticator app, to every other role, and to a client user', function () {
        foreach ([
            staffMember(mfa: false, roles: [roleWith(['ViewAny:Membership'])->name]),
            staffWith([OrdersDesk::PERMISSION, 'Export:OrderDetail', 'Refund:Order', 'Approve:Order', 'Adjust:Allowance']),
        ] as $refused) {
            $this->flushSession();
            signedIn($refused);
            expect($this->get('/admin/people-directory')->status())->not->toBe(200)
                ->and($this->get("/admin/people-directory/person?membership={$this->personA->id}")->status())->not->toBe(200);
        }

        $this->flushSession();
        actAs($this->w['a']['owner']);
        expect($this->get('/admin/people-directory')->status())->not->toBe(200);
    });
});

describe('what it lists', function () {
    it('lists people across both contracts for a super admin', function () {
        signedIn(superAdmin());

        Livewire::test(PeopleDirectory::class)->assertCanSeeTableRecords([memberRecord($this->personA->id), memberRecord($this->personB->id)])
            ->assertSee($this->a->name)->assertSee($this->b->name)->assertSee($this->personA->user->email);
    });

    it('lists only contract A’s people for a staff member limited to A, and 404s B’s person by id', function () {
        signedIn(limitedStaff(['ViewAny:Membership'], [$this->a]));

        Livewire::test(PeopleDirectory::class)->assertCanSeeTableRecords([memberRecord($this->personA->id)])->assertCanNotSeeTableRecords([memberRecord($this->personB->id)])
            ->assertDontSee($this->personB->user->name)->assertDontSee($this->b->name);
        $this->get("/admin/people-directory/person?membership={$this->personA->id}")->assertOk()->assertSee($this->personA->user->name);
        $this->get("/admin/people-directory/person?membership={$this->personB->id}")->assertNotFound();
        $this->get('/admin/people-directory/person?membership=999999')->assertNotFound();
        $this->get('/admin/people-directory/person')->assertNotFound();
    });

    it('lists nobody for a limited staff member with no contracts', function () {
        signedIn(limitedStaff(['ViewAny:Membership']));

        Livewire::test(PeopleDirectory::class)->assertCanNotSeeTableRecords([memberRecord($this->personA->id), memberRecord($this->personB->id)]);
        $this->get("/admin/people-directory/person?membership={$this->personA->id}")->assertNotFound();
    });

    it('keeps filters and search inside the person’s contracts', function () {
        signedIn(limitedStaff(['ViewAny:Membership'], [$this->a]));

        Livewire::test(PeopleDirectory::class)
            ->filterTable('contract', $this->b->id)->assertCanNotSeeTableRecords([memberRecord($this->personA->id), memberRecord($this->personB->id)])
            ->removeTableFilters()
            ->searchTable($this->personB->user->name)->assertCanNotSeeTableRecords([memberRecord($this->personB->id)])
            ->searchTable($this->personB->user->email)->assertCanNotSeeTableRecords([memberRecord($this->personB->id)])
            ->searchTable($this->personA->user->email)->assertCanSeeTableRecords([memberRecord($this->personA->id)]);

        $options = Livewire::test(PeopleDirectory::class)->instance()->getTable()->getFilter('contract')->getOptions();
        expect($options)->toHaveKey($this->a->id)->not->toHaveKey($this->b->id);
    });

    it('has no last-sign-in column, because none is recorded', function () {
        signedIn(superAdmin());
        $columns = collect(Livewire::test(PeopleDirectory::class)->instance()->getTable()->getColumns())->keys()->all();

        expect($columns)->not->toContain('last_sign_in')->not->toContain('last_login_at');
    });
});

describe('the person page', function () {
    it('shows the person inside their own contract, with their orders and links to addresses and allowance', function () {
        signedIn(staffWith(['ViewAny:Membership', OrdersDesk::PERMISSION, 'Adjust:Allowance', 'ViewAny:PersonAddress']));

        $page = $this->get("/admin/people-directory/person?membership={$this->personA->id}")->assertOk()
            ->assertSee($this->personA->user->name)->assertSee($this->a->name)->assertSee('Order #'.$this->w['orderA'])->assertSee('Allowance');
        expect(app(ContractContext::class)->id())->toBe($this->a->id);
        $page->assertDontSee('Order #'.$this->w['orderB']);
        expect(preg_replace('/\s+/', ' ', strip_tags($page->getContent())))
            ->toContain('Order #'.$this->w['orderA'].':')->not->toContain('Order #'.$this->w['orderA'].' :');
    });

    it('hides the links the person may not open', function () {
        signedIn(staffWith(['ViewAny:Membership']));

        $this->get("/admin/people-directory/person?membership={$this->personA->id}")->assertOk()->assertDontSee('/admin/allowances/people')->assertDontSee('/admin/people-addresses');
    });

    it('ends the page when access is taken away mid-session', function () {
        $staff = limitedStaff(['ViewAny:Membership'], [$this->a]);
        signedIn($staff);
        $page = Livewire::withQueryParams(['membership' => $this->personA->id])->test(PersonRecord::class);
        DB::table('staff_contract_access')->where('staff_id', $staff->id)->delete();
        signedIn($staff->fresh());

        $page->call('$refresh')->assertNotFound();
    });
});
