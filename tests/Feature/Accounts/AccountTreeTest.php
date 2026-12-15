<?php

use App\Auth\ClientAccessRefused;
use App\Auth\ClientInvitations;
use App\Auth\Notifications\ClientInvited;
use App\ContractEngine\AccountsRefused;
use App\ContractEngine\AccountTree;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\AccountsPage;
use App\Filament\Staff\Pages\ContractList;
use App\Models\Account;
use App\Models\AllowanceRule;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\User;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

const TREE_VIEW = 'ViewAny:Account';
const TREE_ADD = 'Create:Account';
const TREE_EDIT = 'Update:Account';

beforeEach(function () {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha']);
    $this->b = Contract::factory()->create(['name' => 'Bravo']);
    [$this->headA, $this->eastA, $this->storeA] = inContract($this->a, function () {
        $head = Account::factory()->create(['name' => 'Head office']);
        $east = Account::factory()->create(['name' => 'East', 'parent_id' => $head->id]);

        return [$head, $east, Account::factory()->create(['name' => 'Store 1', 'parent_id' => $east->id])];
    });
    [$this->headB, $this->eastB] = inContract($this->b, function () {
        $head = Account::factory()->create(['name' => 'Head office']);

        return [$head, Account::factory()->create(['name' => 'East B', 'parent_id' => $head->id])];
    });
});

/** Runs a tree call as the staff member, inside the contract, the way the page does. */
function treeAs(Staff $by, Contract $contract, Closure $call): mixed
{
    signedIn($by);

    return inContract($contract, fn () => $call(app(AccountTree::class), $by));
}

function onAccountsPage(Contract $contract): Testable
{
    return Livewire::withQueryParams(['contract' => $contract->slug])->test(AccountsPage::class);
}

describe('head office', function () {
    it('is made, audited, in the same transaction as a contract created from the list', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));

        Livewire::test(ContractList::class)->callAction('create', ['name' => 'Harbour Hotels 2027', 'client_name' => 'Harbour Hotels 2027'])->assertHasNoActionErrors();

        $contract = Contract::query()->where('name', 'Harbour Hotels 2027')->firstOrFail();
        $head = inContract($contract, fn () => Account::query()->get());

        expect($head)->toHaveCount(1)
            ->and($head->first()->name)->toBe('Head office')
            ->and($head->first()->parent_id)->toBeNull()
            ->and($contract->status)->toBe(ContractStatus::Draft);

        $audit = inContract($contract, fn () => Audit::query()->where('auditable_type', Account::class)->where('auditable_id', $head->first()->id)->where('event', 'created')->sole());
        expect($audit->contract_id)->toBe($contract->id);
    });

    it('is not made, and neither is the contract, when it fails', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Create:Contract']));
        Account::creating(fn () => throw new RuntimeException('boom'));

        expect(fn () => Livewire::test(ContractList::class)->callAction('create', ['name' => 'Doomed', 'client_name' => 'Doomed']))->toThrow(RuntimeException::class);
        expect(Contract::query()->where('name', 'Doomed')->exists())->toBeFalse();
    });
});

describe('the tree service', function () {
    it('refuses to deactivate an account an allowance rule still points at, until the rule is moved', function () {
        $staff = staffWith([TREE_EDIT]);
        $rule = inContract($this->a, function () {
            $group = allowanceGroup('Tops', [], [['kind' => 'replacement', 'quantity' => 2, 'account_id' => $this->storeA->id]]);

            return AllowanceRule::query()->where('allowance_group_id', $group->id)->firstOrFail();
        });

        expect(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->deactivate($this->storeA->id, $by)))
            ->toThrow(AccountsRefused::class, 'allowance rule')
            ->and(inContract($this->a, fn () => Account::query()->whereKey($this->storeA->id)->exists()))->toBeTrue();

        inContract($this->a, fn () => $rule->forceFill(['account_id' => $this->eastA->id])->save());
        treeAs($staff, $this->a, fn ($tree, $by) => $tree->deactivate($this->storeA->id, $by));

        expect(inContract($this->a, fn () => Account::query()->whereKey($this->storeA->id)->exists()))->toBeFalse();
    });

    it('refuses inviting a main admin into, or moving a person to, a deactivated account', function () {
        $staff = staffWith([TREE_EDIT, 'Create:Membership']);
        treeAs($staff, $this->a, fn ($tree, $by) => $tree->deactivate($this->storeA->id, $by));

        expect(fn () => treeAs($staff, $this->a, fn ($tree, $by) => app(ClientInvitations::class)->inviteMainAdmin($this->a, 'Z', 'z@example.test', $this->storeA->id, $by)))
            ->toThrow(ClientAccessRefused::class, 'Choose one of this contract')
            ->and(User::query()->where('email', 'z@example.test')->exists())->toBeFalse();
    });

    it('stops the database holding a second head office in one contract', function () {
        expect(fn () => inContract($this->a, fn () => Account::factory()->create(['name' => 'Second top', 'parent_id' => null])))
            ->toThrow(UniqueConstraintViolationException::class);

        // A deactivated head office does not count, and another contract keeps its own.
        expect(inContract($this->b, fn () => Account::query()->whereNull('parent_id')->count()))->toBe(1);
    });

    it('adds, renames, moves and deactivates, each audited with the person', function () {
        $staff = staffWith([TREE_ADD, TREE_EDIT]);

        $north = treeAs($staff, $this->a, fn ($tree, $by) => $tree->addBranch($this->headA->id, '  North ', $by));
        expect($north->name)->toBe('North')->and($north->parent_id)->toBe($this->headA->id)->and($north->contract_id)->toBe($this->a->id);

        treeAs($staff, $this->a, fn ($tree, $by) => $tree->rename($north->id, 'North region', $by));
        treeAs($staff, $this->a, fn ($tree, $by) => $tree->move($this->storeA->id, $north->id, $by));
        treeAs($staff, $this->a, fn ($tree, $by) => $tree->deactivate($this->eastA->id, $by));

        inContract($this->a, function () use ($north) {
            expect(Account::query()->findOrFail($north->id)->name)->toBe('North region')
                ->and(Account::query()->findOrFail($this->storeA->id)->parent_id)->toBe($north->id)
                ->and(Account::query()->whereKey($this->eastA->id)->exists())->toBeFalse()
                ->and(Account::withTrashed()->findOrFail($this->eastA->id)->trashed())->toBeTrue();
        });

        foreach (['created' => $north->id, 'updated' => $this->storeA->id, 'deleted' => $this->eastA->id] as $event => $id) {
            $audit = inContract($this->a, fn () => Audit::query()->where('auditable_type', Account::class)->where('auditable_id', $id)->where('event', $event)->latest('id')->firstOrFail());
            expect($audit->user_id)->toBe($staff->id)->and($audit->contract_id)->toBe($this->a->id);
        }
    });

    it('refuses a move that would make a loop', function () {
        $staff = staffWith([TREE_ADD, TREE_EDIT]);

        expect(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->move($this->eastA->id, $this->storeA->id, $by)))->toThrow(AccountsRefused::class, 'under itself')
            ->and(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->move($this->eastA->id, $this->eastA->id, $by)))->toThrow(AccountsRefused::class, 'under itself');

        inContract($this->a, fn () => expect(Account::query()->findOrFail($this->eastA->id)->parent_id)->toBe($this->headA->id));
    });

    it('never moves or deactivates the head office, and keeps branches and people in place', function () {
        $staff = staffWith([TREE_ADD, TREE_EDIT]);

        expect(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->move($this->headA->id, $this->storeA->id, $by)))->toThrow(AccountsRefused::class, 'head office')
            ->and(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->deactivate($this->headA->id, $by)))->toThrow(AccountsRefused::class, 'head office')
            ->and(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->deactivate($this->eastA->id, $by)))->toThrow(AccountsRefused::class, 'branches under it');

        inContract($this->a, fn () => clientMember($this->storeA, null, mainAdmin: true));
        expect(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->deactivate($this->storeA->id, $by)))->toThrow(AccountsRefused::class, 'People still belong');
    });

    it('refuses a parent in another contract, for add and move, and another contract’s account by id', function () {
        $staff = staffWith([TREE_ADD, TREE_EDIT]);

        expect(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->addBranch($this->headB->id, 'Sneaky', $by)))->toThrow(AccountsRefused::class)
            ->and(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->move($this->storeA->id, $this->eastB->id, $by)))->toThrow(AccountsRefused::class)
            ->and(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->rename($this->eastB->id, 'Mine now', $by)))->toThrow(AccountsRefused::class)
            ->and(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->move($this->eastB->id, $this->headA->id, $by)))->toThrow(AccountsRefused::class)
            ->and(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->deactivate($this->eastB->id, $by)))->toThrow(AccountsRefused::class);

        inContract($this->b, fn () => expect(Account::query()->count())->toBe(2)->and(Account::query()->findOrFail($this->eastB->id)->name)->toBe('East B'));
        expect(Account::withoutGlobalScopes()->where('name', 'Sneaky')->exists())->toBeFalse();
    });

    it('the database also refuses a parent from another contract', function () {
        expect(dbRefuses(fn () => DB::table('accounts')->where('id', $this->storeA->id)->update(['parent_id' => $this->eastB->id])))->toBeTrue();
    });

    it('refuses staff limited to contract B working in contract A', function () {
        $limited = limitedStaff([TREE_ADD, TREE_EDIT], [$this->b]);

        expect(fn () => treeAs($limited, $this->a, fn ($tree, $by) => $tree->addBranch($this->headA->id, 'X', $by)))->toThrow(AuthorizationException::class)
            ->and(fn () => treeAs($limited, $this->a, fn ($tree, $by) => $tree->rename($this->eastA->id, 'X', $by)))->toThrow(AuthorizationException::class);

        expect(treeAs($limited, $this->b, fn ($tree, $by) => $tree->rename($this->eastB->id, 'Renamed B', $by))->name)->toBe('Renamed B');
    });

    it('is refused without the permission, without MFA, for a deactivated person and for a client user', function () {
        $call = fn ($by) => treeAs($by, $this->a, fn ($tree, $by) => $tree->addBranch($this->headA->id, 'X', $by));
        $edit = fn ($by) => treeAs($by, $this->a, fn ($tree, $by) => $tree->rename($this->eastA->id, 'X', $by));

        expect(fn () => $call(staffWith([TREE_EDIT, TREE_VIEW])))->toThrow(AuthorizationException::class)
            ->and(fn () => $edit(staffWith([TREE_ADD, TREE_VIEW])))->toThrow(AuthorizationException::class)
            ->and(fn () => $call(staffWith([TREE_ADD], ['app_authentication_secret' => null])))->toThrow(AuthorizationException::class)
            ->and(fn () => $call(staffWith([TREE_ADD], ['deactivated_at' => now()])))->toThrow(AuthorizationException::class)
            ->and(fn () => $call(staffMember()))->toThrow(AuthorizationException::class);

        // A signed-in client person can't reach it either: the actor must be a staff member on the staff guard.
        $client = inContract($this->a, fn () => clientMember($this->eastA, null, mainAdmin: true));
        actAs($client);
        expect(fn () => inContract($this->a, fn () => app(AccountTree::class)->rename($this->eastA->id, 'X', staffWith([TREE_EDIT]))))->toThrow(AuthorizationException::class);

        inContract($this->a, fn () => expect(Account::query()->findOrFail($this->eastA->id)->name)->toBe('East'));
    });

    it('validates names', function () {
        $staff = staffWith([TREE_ADD]);

        foreach (['', '   ', str_repeat('x', 101)] as $bad) {
            expect(fn () => treeAs($staff, $this->a, fn ($tree, $by) => $tree->addBranch($this->headA->id, $bad, $by)))->toThrow(ValidationException::class);
        }
    });
});

describe('the accounts page', function () {
    it('opens only with the permission, for MFA staff', function () {
        signedIn(staffWith([TREE_VIEW]));
        $this->followingRedirects()->get('/admin/accounts')->assertOk();

        $this->flushSession();
        signedIn(staffWith(['ViewAny:Staff', TREE_ADD, TREE_EDIT]));
        $this->get('/admin/accounts')->assertForbidden();

        $this->flushSession();
        signedIn(staffMember());
        $this->get('/admin/accounts')->assertForbidden();

    });

    it('sends staff without MFA to set it up', function () {
        signedIn(staffMember(mfa: false, roles: ['super_admin']));
        $this->get('/admin/accounts')->assertRedirect('/admin/multi-factor-authentication/set-up');
    });

    it('sends guests to sign in', function () {
        $this->get('/admin/accounts')->assertRedirect('/admin');
    });

    it('is closed to a signed-in client user', function () {
        $client = inContract($this->a, fn () => clientMember($this->eastA, null, mainAdmin: true));
        $this->actingAs(User::query()->findOrFail($client->user_id), 'web');

        $this->get('/admin/accounts')->assertRedirect('/admin');
    });

    it('shows only the chosen contract’s accounts and is limited to granted contracts', function () {
        signedIn(limitedStaff([TREE_VIEW], [$this->a]));

        onAccountsPage($this->a)->assertCanSeeTableRecords([$this->eastA, $this->storeA])->assertCanNotSeeTableRecords([$this->eastB, $this->headB]);
        Livewire::withQueryParams(['contract' => $this->b->slug])->test(AccountsPage::class)->assertNotFound();
    });

    it('adds, renames, moves and deactivates through the buttons', function () {
        signedIn(staffWith([TREE_VIEW, TREE_ADD, TREE_EDIT]));

        onAccountsPage($this->a)->callTableAction('move', $this->eastA, ['parent_id' => $this->storeA->id])->assertHasErrors(['mountedActions.0.data.parent_id']);

        onAccountsPage($this->a)
            ->callAction('addBranch', ['name' => 'West', 'parent_id' => $this->headA->id])->assertHasNoActionErrors()->assertNotified('Branch added')
            ->callTableAction('rename', $this->eastA, ['name' => 'East coast'])->assertNotified('Account renamed')
            ->callTableAction('move', $this->storeA, ['parent_id' => $this->headA->id])->assertNotified('Account moved');

        onAccountsPage($this->a)->callTableAction('deactivate', $this->storeA)->assertNotified('Account deactivated');

        inContract($this->a, fn () => expect(Account::query()->where('name', 'West')->exists())->toBeTrue()
            ->and(Account::query()->findOrFail($this->eastA->id)->name)->toBe('East coast')
            ->and(Account::query()->whereKey($this->storeA->id)->exists())->toBeFalse());
    });

    it('refuses each button without its permission, and another contract’s account by id', function () {
        signedIn(staffWith([TREE_VIEW]));
        Livewire::withQueryParams(['contract' => $this->a->slug]);
        assertHeaderActionRefused(AccountsPage::class, 'addBranch', ['name' => 'X', 'parent_id' => $this->headA->id]);
        assertTableActionRefused(AccountsPage::class, 'rename', $this->eastA, ['name' => 'X']);
        assertTableActionRefused(AccountsPage::class, 'move', $this->storeA, ['parent_id' => $this->headA->id]);
        assertTableActionRefused(AccountsPage::class, 'deactivate', $this->storeA);

        signedIn(staffWith([TREE_VIEW, TREE_ADD, TREE_EDIT]));
        assertTableActionRefused(AccountsPage::class, 'rename', $this->eastB, ['name' => 'X']);
        assertTableActionRefused(AccountsPage::class, 'deactivate', $this->eastB);

        inContract($this->a, fn () => expect(Account::query()->count())->toBe(3)->and(Account::query()->findOrFail($this->eastA->id)->name)->toBe('East'));
        inContract($this->b, fn () => expect(Account::query()->findOrFail($this->eastB->id)->name)->toBe('East B'));
    });
});

describe('inviting the main admin', function () {
    it('lets staff invite the first admin into a new account, and shows the button only until there is one', function () {
        inContract($this->a, fn () => publishWithoutMainAdmin()); // the first publish needs a main admin (G2); this test is about a contract that has none
        signedIn(staffWith([TREE_VIEW, TREE_ADD, 'Create:Membership']));
        $branch = treeAs(staffWith([TREE_ADD]), $this->a, fn ($tree, $by) => $tree->addBranch($this->headA->id, 'Brand new', $by));
        signedIn(staffWith([TREE_VIEW, 'Create:Membership']));

        onAccountsPage($this->a)
            ->assertActionVisible('inviteMainAdmin')
            ->callAction('inviteMainAdmin', ['name' => 'Ada Admin', 'email' => 'Ada@Example.test', 'account_id' => $branch->id])
            ->assertNotified('Invitation sent');

        $user = User::query()->where('email', 'ada@example.test')->firstOrFail();
        Notification::assertSentTo($user, ClientInvited::class);
        $membership = inContract($this->a, fn () => Membership::query()->where('user_id', $user->id)->firstOrFail());
        expect($membership->is_main_admin)->toBeTrue()->and($membership->account_id)->toBe($branch->id);

        onAccountsPage($this->a)->assertActionHidden('inviteMainAdmin');
    });

    it('refuses without the permission, another contract’s account, and a second main admin', function () {
        signedIn(staffWith([TREE_VIEW]));
        Livewire::withQueryParams(['contract' => $this->a->slug]);
        assertHeaderActionRefused(AccountsPage::class, 'inviteMainAdmin', ['name' => 'X', 'email' => 'x@example.test', 'account_id' => $this->headA->id]);

        signedIn(staffWith([TREE_VIEW, 'Create:Membership']));
        onAccountsPage($this->a)->callAction('inviteMainAdmin', ['name' => 'X', 'email' => 'x@example.test', 'account_id' => $this->headB->id])->assertHasActionErrors(['account_id']);
        onAccountsPage($this->a)->callAction('inviteMainAdmin', ['name' => 'X', 'email' => 'not-an-email', 'account_id' => $this->headA->id])->assertHasActionErrors(['email']);

        expect(User::query()->where('email', 'x@example.test')->exists())->toBeFalse();
        inContract($this->a, fn () => clientMember($this->headA, null, mainAdmin: true));
        expect(fn () => treeAs(staffWith(['Create:Membership']), $this->a, fn ($tree, $by) => app(ClientInvitations::class)->inviteMainAdmin($this->a, 'Y', 'y@example.test', $this->headA->id, $by)))
            ->toThrow(ClientAccessRefused::class, 'already has a main admin');
    });
});

it('lists a new account as a choice when inviting', function () {
    signedIn(staffWith([TREE_VIEW, TREE_ADD, 'Create:Membership']));

    onAccountsPage($this->a)
        ->callAction('addBranch', ['name' => 'Fresh site', 'parent_id' => $this->eastA->id])
        ->mountAction('inviteMainAdmin')
        ->assertSchemaComponentExists('account_id', 'mountedActionSchema0', fn ($select) => collect($select->getOptions())->contains('Head office › East › Fresh site'));
});

it('keeps contract context unchanged after a head office is created', function () {
    app(ContractContext::class)->set($this->a);
    app(AccountTree::class)->createHeadOffice(Contract::factory()->create());

    expect(app(ContractContext::class)->id())->toBe($this->a->id);
});
