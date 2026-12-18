<?php

use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\Notifications\ClientInvited;
use App\Auth\PeopleCsvImport;
use App\ContractEngine\ContractSetupProgress;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractHub;
use App\Filament\Staff\Pages\ContractList;
use App\Models\Account;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

const HUB_VIEW = ['ViewAny:Contract'];
const HUB_PEOPLE = ['ViewAny:Contract', 'ViewAny:Account', 'Update:Account', 'Create:Account', 'Create:Membership', 'ViewAny:Membership'];

beforeEach(function () {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha']);
    $this->b = Contract::factory()->create(['name' => 'Bravo']);
    [$this->headA, $this->eastA, $this->storeA, $this->roleA] = inContract($this->a, function () {
        $head = Account::factory()->create(['name' => 'Head office']);
        $east = Account::factory()->create(['name' => 'East', 'parent_id' => $head->id]);

        return [$head, $east, Account::factory()->create(['name' => 'Store 1', 'parent_id' => $east->id]), ClientRole::factory()->create(['name' => 'User', 'level' => 10])];
    });
    [$this->headB, $this->eastB] = inContract($this->b, function () {
        ClientRole::factory()->create(['name' => 'User', 'level' => 10]);
        $head = Account::factory()->create(['name' => 'Head office']);

        return [$head, Account::factory()->create(['name' => 'East', 'parent_id' => $head->id])];
    });
});

function hubAddress(string $line): array
{
    return ['address_recipient' => 'Dock', 'address_line_one' => $line, 'address_suburb' => 'Sydney', 'address_state' => 'NSW', 'address_postcode' => '2000'];
}

function hub(Contract $contract, array $query = []): Testable
{
    return Livewire::withQueryParams($query)->test(ContractHub::class, ['contract' => $contract->slug]);
}

function csvOf(array $rows, array $header = ['name', 'email', 'account', 'role']): string
{
    return implode("\n", array_map(fn (array $row): string => implode(',', array_map(fn (string $cell): string => '"'.str_replace('"', '""', $cell).'"', $row)), [$header, ...$rows]))."\n";
}

function importAs(Contract $contract, string $csv, $staff, bool $send = true): array
{
    signedIn($staff);

    return app(PeopleCsvImport::class)->import($contract, $csv, $send, $staff);
}

describe('opening the hub', function () {
    it('opens for staff who may see the contract list and the contract', function () {
        signedIn(staffWith(HUB_VIEW));

        $this->get("/admin/contracts/{$this->a->slug}")->assertOk()->assertSee('Alpha')->assertSee('Overview');
    });

    it('is refused without the contract permission', function () {
        signedIn(staffWith(['ViewAny:Account']));

        $this->get("/admin/contracts/{$this->a->slug}")->assertForbidden();
    });

    it('is a 404, by id, for a contract the staff member may not see, and for an unknown or odd id', function () {
        signedIn(limitedStaff(HUB_PEOPLE, [$this->a]));

        $this->get("/admin/contracts/{$this->a->slug}")->assertOk();
        $this->get("/admin/contracts/{$this->b->slug}")->assertNotFound();
        $this->get('/admin/contracts/999999/hub')->assertNotFound();
        $this->get('/admin/contracts/abc/hub')->assertNotFound();
    });

    it('ends a Livewire page whose access was taken away', function () {
        $staff = limitedStaff(HUB_PEOPLE, [$this->a]);
        signedIn($staff);
        $page = hub($this->a);

        DB::table('staff_contract_access')->where('staff_id', $staff->id)->delete();

        $page->call('setTab', 'people')->assertNotFound();
    });

    it('is where a contract list row leads (the contract page of the Contracts area)', function () {
        signedIn(staffWith(HUB_VIEW));

        Livewire::test(ContractList::class)->assertCanSeeTableRecords([$this->a])->assertSee(ContractBlueprint::urlFor((string) $this->a->slug), false);
    });

    it('shows every tab to a super admin and only the allowed ones to others', function () {
        signedIn(superAdmin());
        expect(array_keys(hub($this->a)->instance()->tabs()))->toBe(['overview', 'people', 'catalogue', 'allowances', 'orders', 'invoices', 'addresses', 'branding', 'emails', 'history']);

        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account', 'ViewAny:ContractVersion']));
        expect(array_keys(hub($this->a)->instance()->tabs()))->toBe(['overview', 'people', 'addresses', 'history']);
    });

    it('ignores a tab the person may not open', function () {
        signedIn(staffWith(HUB_VIEW));

        expect(hub($this->a, ['tab' => 'people'])->instance()->tab)->toBe('overview')
            ->and(hub($this->a)->call('setTab', 'invoices')->instance()->tab)->toBe('overview');
    });

    it('links the orders and invoices tabs to the inboxes already filtered to this contract', function () {
        signedIn(superAdmin());

        $html = hub($this->a)->call('setTab', 'orders')->html();
        expect(urldecode($html))->toContain('/admin/order-desk?tableFilters[contract][value]='.$this->a->id);

        expect(urldecode(hub($this->a)->call('setTab', 'invoices')->html()))->toContain('/admin/invoices?tableFilters[contract][value]='.$this->a->id);
    });

    it('keeps every page that left the sidebar reachable, from the hub and by its old address', function () {
        signedIn(superAdmin());
        $tabs = ['catalogue' => 'contract-catalogue', 'allowances' => 'allowances/setup', 'addresses' => 'delivery-addresses', 'branding' => 'contract-branding', 'emails' => 'contract-emails', 'history' => 'contract-versions'];

        foreach ($tabs as $tab => $path) {
            expect(hub($this->a)->call('setTab', $tab)->html())->toContain('/admin/'.$path);
        }

        foreach (['accounts', 'allowances/people', 'allowances/setup', 'contract-branding', 'contract-emails', 'contract-overview', 'contract-versions', 'delivery-addresses', 'people-addresses', 'staff-contract-access'] as $path) {
            $this->get("/admin/{$path}?contract={$this->a->slug}")->assertOk();
        }
    });
});

describe('the set-up checklist', function () {
    function progressOf(Contract $contract): array
    {
        return inContract($contract, fn () => app(ContractSetupProgress::class)->forCurrentContract());
    }

    it('starts at nothing done and counts what really exists', function () {
        $fresh = progressOf($this->a);
        expect($fresh['done'])->toBe(0)->and($fresh['total'])->toBe(7)->and($fresh['percent'])->toBe(0);

        inContract($this->a, function () {
            clientMember($this->headA, null, mainAdmin: true);
            $this->headA->forceFill(hubAddress('1 Main St'))->save();
        });

        $now = progressOf($this->a);
        $done = collect($now['steps'])->where('done')->pluck('key')->all();
        expect($done)->toBe(['main_admin', 'address'])->and($now['done'])->toBe(2)->and($now['percent'])->toBe(28);

        $this->a->forceFill(['brand_primary' => '#242256'])->save();
        expect(progressOf($this->a)['done'])->toBe(3);
    });

    it('does not count another contract’s admin, address or branding', function () {
        inContract($this->b, function () {
            clientMember($this->headB, null, mainAdmin: true);
            $this->headB->forceFill(hubAddress('9 Other Rd'))->save();
        });
        $this->b->forceFill(['brand_primary' => '#242256'])->save();

        expect(progressOf($this->a)['done'])->toBe(0);
    });

    it('is shown on the overview', function () {
        signedIn(staffWith(HUB_VIEW));

        hub($this->a)->assertSee('0 of 7 tasks')->assertSee('Invite the main admin');
    });
});

describe('the accounts tree', function () {
    it('lists the tree with each account’s type and people', function () {
        signedIn(staffWith(HUB_PEOPLE));
        inContract($this->a, fn () => $this->storeA->forceFill(['is_sub_agent' => true])->save());

        hub($this->a, ['tab' => 'people'])->assertSee('Head office')->assertSee('East')->assertSee('Store 1')->assertSee('Sub-agent')
            ->assertDontSee('East B');
    });

    it('adds, renames, moves and deactivates through the engine, and audits it', function () {
        signedIn(staffWith(HUB_PEOPLE));
        $page = hub($this->a, ['tab' => 'people']);

        $page->callAction('addBranch', ['name' => 'West', 'parent_id' => $this->headA->id])->assertNotified('Branch added');
        $west = inContract($this->a, fn () => Account::query()->where('name', 'West')->firstOrFail());

        $page->callAction('renameAccount', ['name' => 'West coast'], ['account' => $west->id])->assertNotified('Account renamed');
        $page->callAction('moveAccount', ['parent_id' => $this->eastA->id], ['account' => $west->id])->assertNotified('Account moved');
        expect(inContract($this->a, fn () => $west->fresh()->parent_id))->toBe($this->eastA->id);

        $page->callAction('deactivateAccount', [], ['account' => $west->id])->assertNotified('Account deactivated');
        expect(inContract($this->a, fn () => Account::query()->whereKey($west->id)->exists()))->toBeFalse()
            ->and(inContract($this->a, fn () => Audit::query()->where('auditable_type', Account::class)->where('auditable_id', $west->id)->count()))->toBeGreaterThanOrEqual(4);
    });

    it('refuses a move under the account’s own branch, and under another contract’s account', function () {
        signedIn(staffWith(HUB_PEOPLE));
        hub($this->a, ['tab' => 'people'])->callAction('moveAccount', ['parent_id' => $this->storeA->id], ['account' => $this->eastA->id])->assertHasActionErrors(['parent_id']);
        expect(inContract($this->a, fn () => $this->eastA->fresh()->parent_id))->toBe($this->headA->id);

        hub($this->a, ['tab' => 'people'])->callAction('moveAccount', ['parent_id' => $this->eastB->id], ['account' => $this->storeA->id])->assertHasActionErrors(['parent_id']);
        expect(inContract($this->a, fn () => $this->storeA->fresh()->parent_id))->toBe($this->eastA->id);
    });

    it('never finds another contract’s account by id', function () {
        signedIn(staffWith(HUB_PEOPLE));
        foreach (['renameAccount', 'moveAccount'] as $action) {
            hub($this->a, ['tab' => 'people'])->call('mountAction', $action, ['account' => $this->eastB->id])->assertNotFound();
        }

        hub($this->a, ['tab' => 'people'])->call('mountAction', 'deactivateAccount', ['account' => $this->eastB->id])->call('callMountedAction')->assertNotFound();

        expect(inContract($this->b, fn () => $this->eastB->fresh()->name))->toBe('East');
    });

    it('refuses every account action without the permission, even when crafted', function () {
        signedIn(staffWith([...HUB_VIEW, 'ViewAny:Account']));
        $page = hub($this->a, ['tab' => 'people']);

        foreach (['addBranch', 'renameAccount', 'moveAccount', 'deactivateAccount'] as $name) {
            $component = $page->call('mountAction', $name, ['account' => $this->eastA->id]);
            expect($component->instance()->mountedActions)->toBe([]);
        }

        $page->call('setSignIn', $this->eastA->id, false)->assertForbidden();
        expect(inContract($this->a, fn () => $this->eastA->fresh()->is_sub_agent))->toBeFalse();
    });

    it('switches “people can sign in” off and on without touching the address', function () {
        signedIn(staffWith(HUB_PEOPLE));
        inContract($this->a, fn () => $this->eastA->forceFill(hubAddress('5 High St'))->save());
        $page = hub($this->a, ['tab' => 'people']);

        $page->call('setSignIn', $this->eastA->id, false);
        $east = inContract($this->a, fn () => $this->eastA->fresh());
        expect($east->is_sub_agent)->toBeTrue()->and($east->address_line_one)->toBe('5 High St');

        $page->call('setSignIn', $this->eastA->id, true);
        expect(inContract($this->a, fn () => $this->eastA->fresh()->is_sub_agent))->toBeFalse();
    });

    it('refuses the switch for another contract’s account', function () {
        signedIn(staffWith(HUB_PEOPLE));

        hub($this->a, ['tab' => 'people'])->call('setSignIn', $this->eastB->id, false)->assertNotFound();
        expect(inContract($this->b, fn () => $this->eastB->fresh()->is_sub_agent))->toBeFalse();
    });
});

describe('inviting people', function () {
    it('shows “Invite people” on every tab to staff who may', function () {
        signedIn(superAdmin());

        foreach (['overview', 'people', 'orders'] as $tab) {
            hub($this->a, ['tab' => $tab])->assertActionVisible('invitePeople');
        }

        signedIn(staffWith(HUB_VIEW));
        hub($this->a)->assertActionHidden('invitePeople');
    });

    it('holds invitations while the contract has no published version, with no email', function () {
        signedIn(staffWith(HUB_PEOPLE));

        hub($this->a)->callAction('invitePeople', ['name' => 'Ada Admin', 'email' => 'ada@example.test', 'account_id' => $this->headA->id, 'role' => 'main'])->assertNotified('Invitation saved. It is held until you publish.');

        Notification::assertNothingSent();
        $held = inContract($this->a, fn () => Membership::query()->where('is_main_admin', true)->firstOrFail());
        hub($this->a, ['tab' => 'people'])->assertTableActionVisible('cancelHeldInvitation', $held)->assertSee('Invite held until you publish');
    });

    it('invites the main admin once, then other people into a role', function () {
        inContract($this->a, fn () => publishWithoutMainAdmin());
        signedIn(staffWith(HUB_PEOPLE));

        hub($this->a)->callAction('invitePeople', ['name' => 'Ada Admin', 'email' => 'Ada@Example.test', 'account_id' => $this->headA->id, 'role' => 'main'])->assertNotified('Invitation sent');
        $ada = User::query()->where('email', 'ada@example.test')->firstOrFail();
        Notification::assertSentTo($ada, ClientInvited::class);
        expect(inContract($this->a, fn () => Membership::query()->where('user_id', $ada->id)->value('is_main_admin')))->toBeTrue();

        hub($this->a)->callAction('invitePeople', ['name' => 'Bo Branch', 'email' => 'bo@example.test', 'account_id' => $this->eastA->id, 'role' => (string) $this->roleA->id])->assertNotified('Invitation sent');
        Notification::assertSentTo(User::query()->where('email', 'bo@example.test')->firstOrFail(), ClientInvited::class);
    });

    it('refuses another contract’s account or role, a sub-agent account, and staff without the permission', function () {
        $staff = staffWith(HUB_PEOPLE);
        signedIn($staff);
        $roleB = inContract($this->b, fn () => ClientRole::query()->firstOrFail());

        hub($this->a)->callAction('invitePeople', ['name' => 'X', 'email' => 'x@example.test', 'account_id' => $this->headB->id, 'role' => (string) $this->roleA->id])->assertHasActionErrors(['account_id']);
        hub($this->a)->callAction('invitePeople', ['name' => 'X', 'email' => 'x@example.test', 'account_id' => $this->headA->id, 'role' => (string) $roleB->id])->assertHasActionErrors(['role']);

        inContract($this->a, fn () => $this->eastA->forceFill(['is_sub_agent' => true])->save());
        hub($this->a)->callAction('invitePeople', ['name' => 'X', 'email' => 'x@example.test', 'account_id' => $this->storeA->id, 'role' => (string) $this->roleA->id])->assertHasActionErrors(['account_id']);

        expect(User::query()->where('email', 'x@example.test')->exists())->toBeFalse();

        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account']));
        expect(hub($this->a)->call('mountAction', 'invitePeople')->instance()->mountedActions)->toBe([]);
    });

    it('never sends an invitation into a contract the staff member cannot see', function () {
        $limited = limitedStaff(HUB_PEOPLE, [$this->a]);
        signedIn($limited);

        expect(fn () => app(ClientInvitations::class)->inviteNewByStaff($this->b, 'X', 'x@example.test', $this->headB->id, inContract($this->b, fn () => ClientRole::query()->firstOrFail())->id, $limited, true))
            ->toThrow(AuthorizationException::class)
            ->and(User::query()->where('email', 'x@example.test')->exists())->toBeFalse();

        Notification::assertNothingSent();
    });

    it('lets staff send a waiting person’s invitation, and no one else’s', function () {
        inContract($this->a, fn () => publishContractVersion());
        $staff = staffWith(HUB_PEOPLE);
        signedIn($staff);
        $waiting = app(ClientInvitations::class)->inviteNewByStaff($this->a, 'Wait Person', 'wait@example.test', $this->headA->id, $this->roleA->id, $staff, false);
        Notification::assertNothingSent();

        hub($this->a, ['tab' => 'people'])->callTableAction('sendInvitation', $waiting)->assertNotified('Invitation sent');
        Notification::assertSentTo(User::query()->where('email', 'wait@example.test')->firstOrFail(), ClientInvited::class);

        $other = inContract($this->b, fn () => clientMember($this->headB, ClientRole::query()->firstOrFail()));
        expect(fn () => app(ClientInvitations::class)->sendByStaff($this->a, $other->id, $staff))->toThrow(ClientAccessRefused::class);
    });
});

describe('importing people from a CSV', function () {
    it('adds each good row through the invitation engine, audited, and invites them', function () {
        inContract($this->a, fn () => publishContractVersion());
        $csv = csvOf([['Ann Lee', 'ann@example.test', 'East', 'User'], ['Bob Ray', 'bob@example.test', 'Head office › East › Store 1', '']]);

        $result = importAs($this->a, $csv, staffWith(HUB_PEOPLE));

        expect($result)->toBe(['created' => 2, 'invited' => 2, 'held' => 0, 'without_login' => 0, 'errors' => []]);
        $ann = User::query()->where('email', 'ann@example.test')->firstOrFail();
        Notification::assertSentTo($ann, ClientInvited::class);
        $membership = inContract($this->a, fn () => Membership::query()->where('user_id', $ann->id)->firstOrFail());
        expect($membership->account_id)->toBe($this->eastA->id)->and($membership->contract_id)->toBe($this->a->id)
            ->and(inContract($this->a, fn () => Audit::query()->where('auditable_type', Membership::class)->where('auditable_id', $membership->id)->where('event', 'created')->count()))->toBe(1);
    });

    it('sends no email when invitations are held back', function () {
        $result = importAs($this->a, csvOf([['Ann Lee', 'ann@example.test', 'East', '']]), staffWith(HUB_PEOPLE), send: false);

        expect($result['created'])->toBe(1)->and($result['invited'])->toBe(0);
        Notification::assertNothingSent();
    });

    it('shows each bad row its own error and adds only the good ones', function () {
        $result = importAs($this->a, csvOf([
            ['Good One', 'good@example.test', 'East', 'User'],
            ['Other Contract', 'o@example.test', 'East B', 'User'],      // not an account of this contract
            ['No Email', 'not-an-email', 'East', 'User'],
            ['Good One Again', 'GOOD@example.test', 'East', 'User'],     // duplicate in the file
            ['Bad Role', 'role@example.test', 'East', 'Nope'],
            ['=HYPERLINK("x")', 'f@example.test', 'East', 'User'],        // formula
        ]), staffWith(HUB_PEOPLE));

        expect($result['created'])->toBe(1)
            ->and(collect($result['errors'])->pluck('row')->all())->toBe([3, 4, 5, 6, 7])
            ->and(collect($result['errors'])->firstWhere('row', 3)['message'])->toContain('isn’t in this contract');

        expect(User::query()->whereIn('email', ['o@example.test', 'f@example.test', 'role@example.test'])->count())->toBe(0);
    });

    it('refuses an email that already has an account, without saying whose', function () {
        User::factory()->create(['email' => 'taken@example.test']);

        $result = importAs($this->a, csvOf([['Taken', 'taken@example.test', 'East', 'User']]), staffWith(HUB_PEOPLE));

        expect($result['created'])->toBe(0)->and($result['errors'][0]['message'])->toContain('We can’t invite this email');
    });

    it('refuses rows under a sub-agent account and ambiguous account names', function () {
        inContract($this->a, function () {
            $this->eastA->forceFill(['is_sub_agent' => true])->save();
            Account::factory()->create(['name' => 'Depot', 'parent_id' => $this->headA->id]);
            Account::factory()->create(['name' => 'Depot', 'parent_id' => $this->eastA->id]);
        });

        $result = importAs($this->a, csvOf([['A One', 'a1@example.test', 'Store 1', 'User'], ['B Two', 'b2@example.test', 'Depot', 'User'], ['C Three', 'c3@example.test', 'Head office › Depot', 'User']]), staffWith(HUB_PEOPLE));

        expect($result['created'])->toBe(1)
            ->and(collect($result['errors'])->pluck('message')->join(' '))->toContain('sub-agent')->toContain('Two accounts share this name');
    });

    it('refuses a file with the wrong columns, too many rows, too much data or the wrong encoding', function () {
        $staff = staffWith(HUB_PEOPLE);

        expect(fn () => importAs($this->a, "name,email\nA,a@example.test\n", $staff))->toThrow(ClientAccessRefused::class, 'name the columns');

        $many = csvOf(array_map(fn (int $i): array => ["Person {$i}", "p{$i}@example.test", 'East', ''], range(1, PeopleCsvImport::MAX_ROWS + 1)));
        expect(fn () => importAs($this->a, $many, $staff))->toThrow(ClientAccessRefused::class, 'up to 200')
            ->and(fn () => importAs($this->a, str_repeat('x', PeopleCsvImport::MAX_BYTES + 1), $staff))->toThrow(ClientAccessRefused::class, 'too big')
            ->and(fn () => importAs($this->a, "name,email,account\n\xFF\xFE,a@example.test,East\n", $staff))->toThrow(ClientAccessRefused::class, 'UTF-8');

        expect(User::query()->where('email', 'like', 'p%@example.test')->count())->toBe(0);
    });

    it('is refused for staff without the permission and for a contract they cannot see', function () {
        $csv = csvOf([['Ann Lee', 'ann@example.test', 'East', 'User']]);

        expect(fn () => importAs($this->a, $csv, staffWith(['ViewAny:Contract', 'ViewAny:Account'])))->toThrow(AuthorizationException::class)
            ->and(fn () => importAs($this->b, csvOf([['Ann Lee', 'ann@example.test', 'East', 'User']]), limitedStaff(HUB_PEOPLE, [$this->a])))->toThrow(AuthorizationException::class);

        expect(User::query()->where('email', 'ann@example.test')->exists())->toBeFalse();
        Notification::assertNothingSent();
    });

    it('offers the Import people action only to staff who may invite, and refuses it when crafted', function () {
        signedIn(staffWith(HUB_PEOPLE));
        hub($this->a)->assertActionVisible('importPeople');

        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account']));
        hub($this->a)->assertActionHidden('importPeople');
        expect(hub($this->a)->call('mountAction', 'importPeople')->instance()->mountedActions)->toBe([]);
    });
});

describe('names and emails need the People directory permission', function () {
    beforeEach(function () {
        inContract($this->a, fn () => Membership::factory()->mainAdmin()->create([
            'user_id' => User::factory()->create(['name' => 'Zelda Secretname', 'email' => 'zelda.secret@example.test', 'activated_at' => now()])->id,
            'account_id' => $this->headA->id,
        ]));
    });

    it('shows no name or email on the overview or accounts tabs without ViewAny:Membership', function (array $permissions) {
        signedIn(staffWith($permissions));

        foreach ([[], ['tab' => 'people']] as $query) {
            hub($this->a, $query)->assertDontSee('Zelda Secretname')->assertDontSee('zelda.secret@example.test')
                ->assertDontSeeHtml('data-test="hub-admins"')->assertDontSeeHtml('data-test="hub-main-admin"');
        }
    })->with([
        'account viewer' => [['ViewAny:Contract', 'ViewAny:Account']],
        'contract viewer' => [['ViewAny:Contract']],
    ]);

    it('shows them with ViewAny:Membership, in the admins cards and the People table', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account', 'ViewAny:Membership']));

        hub($this->a)->assertSee('Zelda Secretname');
        hub($this->a, ['tab' => 'people'])->assertSee('Zelda Secretname')->assertSee('zelda.secret@example.test');
    });

    it('never lists the people table to a person without the permission, even when asked by id', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account']));
        $id = inContract($this->a, fn () => Membership::query()->where('is_main_admin', true)->value('id'));

        hub($this->a, ['tab' => 'people'])->assertCanNotSeeTableRecords([Membership::withoutGlobalScopes()->find($id)]);
    });
});

describe('the invite hint on the people tab', function () {
    it('says invites wait for publishing before the first version, and go at once after it', function () {
        signedIn(superAdmin());
        hub($this->a, ['tab' => 'people'])->assertSee('They get a sign-in link when you publish.')->assertDontSee('straight away');

        inContract($this->a, fn () => publishSnapshotDirect());
        hub($this->a, ['tab' => 'people'])->assertSee('They get a sign-in link by email straight away.')->assertDontSee('when you publish. You can do this later');
    });
});
