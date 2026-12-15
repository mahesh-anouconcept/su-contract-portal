<?php

use App\Allowances\StaffActor as AllowanceStaffActor;
use App\Auth\RestoreGrants;
use App\Auth\StaffContractGrants;
use App\Auth\StaffContracts;
use App\ContractEngine\StaffActor as EngineStaffActor;
use App\Filament\Staff\Pages\AllowanceRequestsPage;
use App\Filament\Staff\Pages\ContractBuilder;
use App\Filament\Staff\Pages\ContractCatalogue;
use App\Filament\Staff\Pages\ContractEmailsPage;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\PeopleAllowances;
use App\Filament\Staff\Pages\RecycleBinPage;
use App\Models\Account;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\OrderDetail;
use App\Models\Scopes\ContractScope;
use App\Models\StaffContractAccess;
use App\Orders\OrderApprovals;
use App\Orders\OrderExits;
use App\Restore\RecycleBin;
use App\Restore\RestoreRefused;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

/*
 * Task 11A: a staff member limited to contract A reaches nothing of contract B, through every
 * staff screen, picker, link, record id and action that names a contract.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    usePanel('lunar');
});

/** Limited to A, with every permission the screens under test need. */
function leakStaff(): Staff
{
    return limitedStaff([
        'ViewAny:Contract', 'Update:Contract', 'Create:Contract', 'Approve:Order', 'Cancel:Order', 'Adjust:Allowance',
        'ViewAny:ContractCatalogue', 'View:ContractEmailsPage', 'Publish:Contract',
    ], [test()->a]);
}

describe('contract lists, pickers and links', function () {
    it('lists only contract A in the contract list, and 404s contract B’s builder by slug and by id', function () {
        signedIn(leakStaff());

        Livewire::test(ContractList::class)->assertCanSeeTableRecords([$this->a])->assertCanNotSeeTableRecords([$this->b]);
        $this->get("/admin/contracts/{$this->a->slug}/rules")->assertOk();
        $this->get("/admin/contracts/{$this->b->slug}/rules")->assertNotFound();
        $this->get("/admin/contracts/{$this->b->id}")->assertNotFound();
    });

    it('ends a builder page when access is taken away mid-session', function () {
        $staff = leakStaff();
        signedIn($staff);
        $page = Livewire::test(ContractBuilder::class, ['contract' => $this->a->slug]);

        asStaff(superAdmin(), fn () => app(StaffContractGrants::class)->set($staff, true, [$this->b->id], signedIn(superAdmin())));
        // The signed-in staff guard still names the limited person; the reader asks the database again.
        signedIn($staff->fresh());

        expect(fn () => $page->call('$refresh'))->toThrow(ModelNotFoundException::class);
    });

    it('offers only contract A in the catalogue picker and finds nothing for B', function () {
        signedIn(leakStaff());
        $page = Livewire::test(ContractCatalogue::class);
        $select = $page->instance()->form->getComponent('contractId');

        expect($select->getSearchResults(''))->toHaveKey($this->a->id)->not->toHaveKey($this->b->id)
            ->and($select->getOptionLabel())->toBe($this->a->name);

        $page->set('data.contractId', $this->b->id)->set('contractId', $this->b->id);
        expect($page->instance()->contract())->toBeNull();
    });

    it('offers only contract A on the emails page, and ignores contract B’s id', function () {
        signedIn(leakStaff());
        $page = Livewire::test(ContractEmailsPage::class);

        expect($page->instance()->contractOptions())->toHaveKey($this->a->slug)->not->toHaveKey($this->b->slug);

        $page->set('contractSlug', $this->b->slug);
        expect($page->instance()->rows())->toBeArray();
        $page->call('toggle', 'shipped');
        expect(DB::table('contract_email_settings')->where('contract_id', $this->b->id)->count())->toBe(0);
    });

    it('treats a ?contract= link to B as no contract on the in-contract pages, and 404s the work-in-one pages', function () {
        signedIn(leakStaff());

        $this->get("/admin/allowances/people?contract={$this->b->slug}")->assertNotFound();
        $this->get("/admin/contracts/{$this->b->slug}/allowances/people")->assertOk()->assertSee('Choose a contract to start.')
            ->assertDontSee($this->w['b']['eastUser']->user->name);
        $this->get('/admin/order-approvals')->assertOk()->assertSee($this->w['a']['eastUser']->user->name)->assertDontSee($this->w['b']['eastUser']->user->name);
        $this->get("/admin/order-approvals?contract={$this->b->slug}")->assertOk()->assertDontSee($this->w['b']['eastUser']->user->name);
    });

    it('never errors on the approvals page, and shows nothing of B however it is opened', function () {
        signedIn(leakStaff());

        $this->get('/admin/order-approvals')->assertOk()->assertDontSee($this->w['b']['eastUser']->user->name);
        Livewire::test(OrderApprovalsPage::class)->assertOk()->call('$refresh')->assertOk()->filterTable('contract', $this->b->id)->assertCountTableRecords(0);
        Livewire::withQueryParams(['contract' => $this->b->slug])->test(OrderApprovalsPage::class)->assertOk()->call('$refresh')->assertOk()->assertDontSee($this->w['b']['eastUser']->user->name);
    });

    it('offers only contract A in the contract filter of the inboxes and the picker of the in-contract pages', function () {
        signedIn(leakStaff());
        Livewire::test(OrderApprovalsPage::class)->assertSee($this->a->name)->assertDontSee($this->b->name);
        Livewire::withQueryParams(['contract' => $this->a->slug])->test(PeopleAllowances::class)
            ->mountAction('chooseContract')->assertSee($this->a->name)->assertDontSee($this->b->name);
    });

    it('empties an inbox when access is taken away mid-session', function () {
        $staff = leakStaff();
        signedIn($staff);
        $page = Livewire::test(OrderApprovalsPage::class)->assertSee($this->w['a']['eastUser']->user->name);
        StaffContractAccess::query()->where('staff_id', $staff->id)->get()->each->delete();
        signedIn($staff->fresh());

        $page->call('$refresh')->assertDontSee($this->w['a']['eastUser']->user->name);

        // A crafted action on the record they could see a moment ago is refused, and the order does not change.
        $before = DB::table('order_details')->where('order_id', $this->w['orderA'])->value('state');
        assertTableActionRefused(OrderApprovalsPage::class, 'approve', OrderDetail::query()->withoutGlobalScope(ContractScope::class)->where('order_id', $this->w['orderA'])->firstOrFail(), ['note' => 'x']);
        expect(DB::table('order_details')->where('order_id', $this->w['orderA'])->value('state'))->toBe($before);
    });

    it('leaves a super admin and an all-contracts person able to open both contracts', function () {
        foreach ([superAdmin(), staffWith(['ViewAny:Contract', 'Approve:Order'], ['contracts_limited' => false])] as $staff) {
            $this->flushSession();
            signedIn($staff);
            $this->get("/admin/contracts/{$this->b->slug}/overview")->assertOk();
            $this->get("/admin/order-approvals?contract={$this->b->slug}")->assertOk()->assertSee($this->w['b']['eastUser']->user->name);
        }
    });

    it('shows a limited person with no contracts empty lists and no contract by id', function () {
        signedIn(limitedStaff(['ViewAny:Contract', 'Approve:Order', 'Adjust:Allowance']));

        Livewire::test(ContractList::class)->assertCanNotSeeTableRecords([$this->a, $this->b]);
        $this->get("/admin/contracts/{$this->a->slug}")->assertNotFound();
        Livewire::test(AllowanceRequestsPage::class)->assertCountTableRecords(0);
    });
});

describe('the recycle bin', function () {
    beforeEach(function () {
        $this->staff = leakStaff();
        $admin = superAdmin();
        // Allow the limited person to restore (a super admin grants it, with a code).
        test()->actingAs($admin, 'staff');
        stepUp($admin, 'grant-restore', $this->staff->id);
        app(RestoreGrants::class)->grant($this->staff, $admin);
        inContract($this->a, fn () => $this->w['a']['east']->delete());
        inContract($this->b, fn () => $this->w['b']['east']->delete());
        $this->theirs = inContract($this->b, fn () => Account::onlyTrashed()->sole());
        $this->ours = inContract($this->a, fn () => Account::onlyTrashed()->sole());
        signedIn($this->staff);
    });

    it('lists contract A only, and offers only A in every contract choice', function () {
        $page = Livewire::test(RecycleBinPage::class)->filterTable('kind', Account::class)->filterTable('contract', $this->a->id)
            ->assertCanSeeTableRecords([$this->ours]);
        $page->filterTable('contract', $this->b->id)->assertCanNotSeeTableRecords([$this->theirs, $this->ours]);

        $contracts = Livewire::test(RecycleBinPage::class)->instance()->getTable()->getFilter('contract')->getOptions();
        expect($contracts)->toHaveKey($this->a->id)->not->toHaveKey($this->b->id);
    });

    it('refuses restore, rebuild, preview and archive of contract B’s records and contract', function () {
        $bin = app(RecycleBin::class);
        $before = DB::table('accounts')->whereNotNull('deleted_at')->count();

        $calls = [
            'restore' => fn () => $bin->restoreAsStaff(Account::class, $this->theirs->id, $this->staff),
            'preview' => fn () => $bin->previewRebuild(Account::class, $this->theirs->id, Carbon::now(), $this->staff),
            'rebuild' => fn () => $bin->rebuildFromAudit(Account::class, $this->theirs->id, Carbon::now(), $this->staff),
            'archive' => fn () => $bin->archiveContract($this->b, $this->staff),
            'restore archive' => fn () => $bin->restoreArchivedContract($this->b, $this->staff),
        ];

        foreach ($calls as $name => $call) {
            expect($call)->toThrow(RestoreRefused::class);
        }

        expect(DB::table('accounts')->whereNotNull('deleted_at')->count())->toBe($before)
            ->and(Contract::query()->findOrFail($this->b->id)->status->value)->not->toBe('archived');
    });

    it('still restores contract A’s own record for the same limited person, and not B’s by a crafted call', function () {
        $page = Livewire::test(RecycleBinPage::class)->filterTable('kind', Account::class)->filterTable('contract', $this->a->id);
        $page->callTableAction('restore', $this->ours, ['code' => totp($this->staff)]);

        expect(inContract($this->a, fn () => Account::onlyTrashed()->find($this->ours->id)))->toBeNull();

        session()->forget('filament.notifications'); // the success message of the restore above
        assertTableActionRefused(RecycleBinPage::class, 'restore', $this->theirs, ['code' => totp($this->staff, 1)]);
        expect(inContract($this->b, fn () => Account::onlyTrashed()->find($this->theirs->id)))->not->toBeNull();
    });
});

describe('actions inside a contract', function () {
    it('refuses approve, reject and cancel of contract B’s order by a staff member limited to A, changing nothing', function () {
        $staff = signedIn(leakStaff());
        $before = orderData();

        inContract($this->b, function () use ($staff) {
            expect(fn () => app(OrderApprovals::class)->approve($this->w['orderB'], $staff))->toThrow(AuthorizationException::class)
                ->and(fn () => app(OrderApprovals::class)->reject($this->w['orderB'], $staff, 'Not this one'))->toThrow(AuthorizationException::class)
                ->and(fn () => app(OrderExits::class)->cancel($this->w['orderB'], $staff, 'Nope'))->toThrow(AuthorizationException::class)
                ->and(fn () => AllowanceStaffActor::assert($staff, 'Adjust:Allowance'))->toThrow(AuthorizationException::class)
                ->and(fn () => EngineStaffActor::require($staff, 'Update:Contract'))->toThrow(AuthorizationException::class);
        });

        expect(orderData())->toBe($before);

        // The same person may act in A.
        inContract($this->a, function () use ($staff) {
            AllowanceStaffActor::assert($staff, 'Adjust:Allowance');
            EngineStaffActor::require($staff, 'Update:Contract');
            app(OrderApprovals::class)->approve($this->w['orderA'], $staff);
        });
        expect(stateOf($this->w['orderA']))->toBe('approved');
    });

    it('lets an all-contracts staff member and a super admin act in B', function () {
        foreach ([superAdmin(), staffWith(['Adjust:Allowance', 'Update:Contract'], ['contracts_limited' => false])] as $staff) {
            signedIn($staff);
            inContract($this->b, function () use ($staff) {
                AllowanceStaffActor::assert($staff, 'Adjust:Allowance');
                EngineStaffActor::require($staff, 'Update:Contract');
            });
        }
    });
});

describe('creating a contract', function () {
    it('lets a limited person open the contract they just created, and nobody else’s', function () {
        $staff = signedIn(leakStaff());

        Livewire::test(ContractList::class)->callAction('create', ['name' => 'Fresh contract', 'client_name' => 'Fresh Pty Ltd']);
        $fresh = Contract::query()->where('name', 'Fresh contract')->firstOrFail();

        expect(StaffContracts::allows($staff->fresh(), $fresh->id))->toBeTrue()->and(StaffContracts::allows($staff->fresh(), $this->b->id))->toBeFalse();
        $this->get("/admin/contracts/{$fresh->slug}/overview")->assertOk();

        // Only a contract created in this request, and only for the person who made it.
        expect(fn () => app(StaffContractGrants::class)->grantToCreator(Contract::query()->findOrFail($this->b->id), $staff))->toThrow(Exception::class)
            ->and(StaffContracts::allows($staff->fresh(), $this->b->id))->toBeFalse();
    });
});

describe('who is told about orders', function () {
    it('sends staff approval notices only to staff who hold the permission and may see the contract', function () {
        $sees = limitedStaff(['Approve:Order'], [$this->a]);
        $wrongContract = limitedStaff(['Approve:Order'], [$this->b]);
        $noRows = limitedStaff(['Approve:Order']);
        $noPermission = limitedStaff(['Cancel:Order'], [$this->a]);
        $all = staffWith(['Approve:Order'], ['contracts_limited' => false]);
        $admin = superAdmin();
        $inactive = limitedStaff(['Approve:Order'], [$this->a], ['deactivated_at' => now()]);
        $noMfa = staffWith(['Approve:Order'], ['contracts_limited' => false]);
        $noMfa->forceFill(['app_authentication_secret' => null])->save();

        $ours = [$sees->id, $wrongContract->id, $noRows->id, $noPermission->id, $all->id, $admin->id, $inactive->id, $noMfa->id];
        $forA = StaffContracts::recipientsFor($this->a->id, 'Approve:Order')->pluck('id')->intersect($ours)->sort()->values()->all();
        $forB = StaffContracts::recipientsFor($this->b->id, 'Approve:Order')->pluck('id')->intersect($ours)->sort()->values()->all();

        expect($forA)->toBe(collect([$sees->id, $all->id, $admin->id, $noMfa->id])->diff([$noMfa->id])->sort()->values()->all())
            ->and($forB)->toBe(collect([$wrongContract->id, $all->id, $admin->id])->sort()->values()->all());
    });
});

it('writes an audit row for every contract access change', function () {
    $rows = DB::table('audits')->whereNull('contract_id')->where('auditable_type', (new StaffContractAccess)->getMorphClass())->count();
    limitedStaff([], [$this->a]);

    expect(DB::table('audits')->whereNull('contract_id')->where('auditable_type', (new StaffContractAccess)->getMorphClass())->count())->toBe($rows + 1)
        ->and(Audit::class)->toBeString();
});
