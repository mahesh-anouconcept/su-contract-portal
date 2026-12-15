<?php

use App\Auth\ClientInvitations;
use App\Auth\Notifications\ClientInvited;
use App\ContractEngine\ContractVersions;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\ContractSetup;
use App\Models\Account;
use App\Models\Audit;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\Membership;
use App\Models\User;
use App\Models\UserInvitation;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

const SETUP_STAFF = ['ViewAny:Contract', 'Update:Contract', 'Publish:Contract', 'ViewAny:Account', 'Update:Account', 'Create:Account', 'Create:Membership', 'ViewAny:Membership'];

beforeEach(function () {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha Schools']);
    $this->b = Contract::factory()->create(['name' => 'Bravo Hotels']);
    [$this->headA, $this->eastA] = inContract($this->a, function () {
        ClientRole::factory()->create(['name' => 'User', 'level' => 10]);
        $head = Account::factory()->create(['name' => 'Head office']);

        return [$head, Account::factory()->create(['name' => 'East', 'parent_id' => $head->id])];
    });
    [$this->headB] = inContract($this->b, function () {
        ClientRole::factory()->create(['name' => 'User', 'level' => 10]);

        return [Account::factory()->create(['name' => 'Head office'])];
    });
});

function setupPage(Contract $contract, string $step = 'overview')
{
    return Livewire::withQueryParams(['step' => $step])->test(ContractSetup::class, ['contract' => $contract->slug]);
}

describe('access', function () {
    it('opens for staff who may see contracts and shows the six steps', function () {
        signedIn(staffWith(SETUP_STAFF));

        // The address opens the editor's Client group; the old screen is still reachable through Livewire until it is removed.
        $this->get("/admin/contracts/{$this->a->slug}/setup")->assertStatus(302)->assertRedirect("/admin/contracts/{$this->a->slug}/edit?group=client");
        setupPage($this->a)->assertSee('Set up Alpha Schools')->assertSee('Not live yet. Nothing is sent to anyone until you publish.')->assertSee('Client')->assertSee('People')->assertSee('Catalogue')->assertSee('Rules')->assertSee('Branding')->assertSee('Publish')
            ->assertSee('What’s left before you can publish');
    });

    it('is refused for staff without the contract permission', function () {
        signedIn(staffWith(['ViewAny:Account']));

        $this->get("/admin/contracts/{$this->a->slug}/setup")->assertForbidden();
    });

    it('is a 404, by slug and by id, for a contract the staff member may not see', function () {
        signedIn(limitedStaff(SETUP_STAFF, [$this->a]));

        $this->get("/admin/contracts/{$this->a->slug}/setup")->assertStatus(302);
        $this->get("/admin/contracts/{$this->b->slug}/setup")->assertNotFound();
        $this->get("/admin/contracts/{$this->a->id}/setup")->assertNotFound();
        $this->get('/admin/contracts/999999/setup')->assertNotFound();
    });

    it('ends a Livewire page whose access was taken away', function () {
        $staff = limitedStaff(SETUP_STAFF, [$this->a]);
        signedIn($staff);
        $page = setupPage($this->a);

        DB::table('staff_contract_access')->where('staff_id', $staff->id)->delete();

        $page->call('setStep', 'people')->assertNotFound();
    });

    it('is where a new contract leads', function () {
        signedIn(staffWith([...SETUP_STAFF, 'Create:Contract']));

        Livewire::test(ContractList::class)->callAction('create', ['name' => 'Fresh Co', 'client_name' => 'Fresh Co Pty Ltd'])->assertRedirect(ContractEditor::getUrl(['contract' => Contract::query()->where('name', 'Fresh Co')->value('slug'), 'group' => 'client']));
    });
});

describe('the People step holds invitations until publish', function () {
    it('holds the main admin invitation, sends no email, and shows it as held with cancel', function () {
        signedIn(staffWith(SETUP_STAFF));

        setupPage($this->a, 'people')->callAction('invitePeople', ['name' => 'Karen Lowe', 'email' => 'karen@example.test', 'account_id' => $this->headA->id, 'role' => 'main'])
            ->assertNotified('Invitation saved. It is held until you publish.');

        Notification::assertNothingSent();
        $membership = inContract($this->a, fn () => Membership::query()->where('is_main_admin', true)->firstOrFail());
        setupPage($this->a, 'people')->assertSee('Scheduled')->assertSee('Invite email sends when you publish')->assertSee('Karen Lowe')->assertSee('Change')
            ->call('cancelHeldInvitation', $membership->id)->assertNotified('Held invitation cancelled');
        expect(inContract($this->a, fn () => UserInvitation::query()->held()->count()))->toBe(0);
    });

    it('lists held invitations on the overview as "sends on publish"', function () {
        $staff = signedIn(staffWith(SETUP_STAFF));
        app(ClientInvitations::class)->inviteMainAdmin($this->a, 'Karen Lowe', 'karen@example.test', $this->headA->id, $staff);

        setupPage($this->a)->assertSee('Invites ready to send')->assertSee('Karen Lowe')->assertSee('Sends on publish');
    });

    it('refuses cancelling another contract’s held invitation', function () {
        $staff = signedIn(staffWith(SETUP_STAFF));
        $other = app(ClientInvitations::class)->inviteMainAdmin($this->b, 'Bea Bravo', 'bea@example.test', $this->headB->id, $staff);

        setupPage($this->a, 'people')->call('cancelHeldInvitation', $other->id)->assertNotified('Not changed');

        expect(inContract($this->b, fn () => UserInvitation::query()->held()->count()))->toBe(1);
    });

    it('refuses staff who may not invite', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account']));

        setupPage($this->a, 'people')->assertActionHidden('invitePeople');
    });
});

describe('the account menus', function () {
    it('lets allowed staff rename and add under an account from its menu, and pre-fills the invite for that account', function () {
        signedIn(staffWith(SETUP_STAFF));

        setupPage($this->a, 'people')->assertSee('More for East')
            ->callAction(TestAction::make('renameAccount')->arguments(['account' => $this->eastA->id]), ['name' => 'East campus'])->assertNotified('Account renamed')
            ->callAction(TestAction::make('addBranch')->arguments(['account' => $this->eastA->id]), ['name' => 'North wing', 'parent_id' => $this->eastA->id])->assertNotified('Branch added')
            ->mountAction(TestAction::make('invitePeople')->arguments(['account' => $this->eastA->id]))->assertSchemaStateSet(['account_id' => $this->eastA->id]);

        expect(inContract($this->a, fn () => Account::query()->whereKey($this->eastA->id)->value('name')))->toBe('East campus');
    });

    it('shows no menus and refuses the menu actions to staff who may only view', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account']));

        setupPage($this->a, 'people')->assertDontSee('More for East')
            ->assertActionHidden('invitePeople')
            ->assertActionDisabled(TestAction::make('renameAccount')->arguments(['account' => $this->eastA->id]))
            ->assertActionDisabled(TestAction::make('addBranch')->arguments(['account' => $this->eastA->id]));
    });

    it('does not reach an account of another contract from the menu', function () {
        signedIn(staffWith(SETUP_STAFF));

        setupPage($this->a, 'people')->mountAction(TestAction::make('renameAccount')->arguments(['account' => $this->headB->id]))->assertNotFound();
        expect(inContract($this->b, fn () => Account::query()->whereKey($this->headB->id)->value('name')))->toBe('Head office');
    });
});

describe('the Client step', function () {
    it('saves the client name and dates through the contract parts, audited', function () {
        signedIn(staffWith(SETUP_STAFF));
        $this->a->forceFill(['status' => ContractStatus::Draft])->save(); // a live contract keeps its contact (CB1), and the guided set-up is for drafts

        setupPage($this->a, 'client')->fillForm(['client_name' => 'Alpha Schools Ltd', 'ends_on' => null])->call('saveClient')->assertNotified('Client saved');

        expect($this->a->fresh()->client_name)->toBe('Alpha Schools Ltd')
            ->and(Audit::query()->where('auditable_type', ContractPart::class)->where('contract_id', $this->a->id)->exists())->toBeTrue();
    });

    it('refuses saving without the update permission', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        setupPage($this->a, 'client')->call('saveClient')->assertForbidden();
    });
});

describe('publish from the guided set-up', function () {
    it('lists every problem before publishing, each linking to its step', function () {
        signedIn(staffWith(SETUP_STAFF));

        setupPage($this->a, 'publish')->assertSee('things need fixing first')->assertSee('Add products to this contract')->assertSee('Choose the main admin');
    });

    it('publishes a complete contract, then sends the held invitation exactly once', function () {
        $staff = signedIn(staffWith(SETUP_STAFF));
        app(ClientInvitations::class)->inviteMainAdmin($this->a, 'Karen Lowe', 'karen@example.test', $this->headA->id, $staff);
        inContract($this->a, function () use ($staff) {
            completeContract($staff);
            contractProduct();
        });
        $page = setupPage($this->a, 'publish');
        Notification::assertNothingSent();

        $page->callAction('publish', ['effective_on' => now('Australia/Sydney')->toDateString(), 'allowance_mode' => 'next_reset']);

        Notification::assertSentToTimes(User::query()->where('email', 'karen@example.test')->firstOrFail(), ClientInvited::class, 1);
        expect(inContract($this->a, fn () => app(ContractVersions::class)->live()))->not->toBeNull();
    });
});
