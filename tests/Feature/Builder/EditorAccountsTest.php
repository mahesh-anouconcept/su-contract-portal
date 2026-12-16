<?php

use App\Auth\ClientPermissions;
use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

/*
 * CB1 group 2, Accounts and access (Figma B-04, B-05): the tree and the client roles are live data (applies now); Levels and
 * limits and the Access ceiling are rule blocks that autosave to the draft.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Harbour Council', 'client_name' => 'Harbour Council', 'status' => ContractStatus::Draft]);
    [$this->headA, $this->eastA] = inContract($this->a, function () {
        $head = Account::factory()->create(['name' => 'Head office']);
        ClientRole::factory()->create(['name' => 'Branch manager', 'level' => 50, 'permissions' => ['orders.approve']]);

        return [$head, Account::factory()->create(['name' => 'East', 'parent_id' => $head->id])];
    });
    $this->eastB = inContract($this->b, function () {
        $head = Account::factory()->create(['name' => 'Head office']);

        return Account::factory()->create(['name' => 'East B', 'parent_id' => $head->id]);
    });
});

function accountsEditor(Contract $contract): Testable
{
    return Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'accounts');
}

function accountsStaff(array $extra = []): Staff
{
    return builderStaff(['ViewAny:Account', 'Create:Account', 'Update:Account', ...$extra]);
}

it('shows the tree, the two rule blocks and the roles inside the editor, with no link to the old editor', function () {
    signedIn(accountsStaff());

    accountsEditor($this->a)->assertSeeHtml('data-test="accounts-tree"')->assertSee('East')->assertSee('Levels and limits')->assertSee('2 levels: Head office, Branch · clients may not add branches · no limits')->assertSee('Back: Client')->assertSee('Access ceiling')
        ->assertSeeHtml('data-test="client-roles"')->assertSee('Branch manager')->assertDontSee('Open the current editor')->assertDontSee('Open accounts')
        ->assertDontSee('Harbour Council')->assertDontSee('East B');
});

it('autosaves the limits and the access ceiling to the draft', function () {
    signedIn(accountsStaff());

    $page = accountsEditor($this->a)->set('data.structure_limits.levels', 2);
    $page->assertSet('status.structure_limits.state', 'saved')
        ->set('data.access_ceiling.permissions', [ClientPermissions::VIEW_ORDERS])->assertSet('status.access_ceiling.state', 'saved');

    $limits = collect(ContractPart::query()->where('part', 'people_accounts')->firstOrFail()->blocks)->firstWhere('type', 'structure_limits');
    expect($limits['data']['levels'])->toBe(2);

    $page->set('data.structure_limits.max_users', 10)->set('data.structure_limits.max_users_per_branch', 20)->assertSet('status.structure_limits.state', 'not_saved');
});

it('adds, renames, moves and deactivates an account in the tree, through the audited service', function () {
    signedIn(accountsStaff());

    $page = accountsEditor($this->a)->set('data.structure_limits.levels', 5)->assertSet('status.structure_limits.state', 'saved')->set('newAccountName', 'West')->call('addAccountInline')->assertSet('newAccountName', '');
    $west = inContract($this->a, fn () => Account::query()->where('name', 'West')->firstOrFail());
    expect($west->parent_id)->toBe($this->headA->id);

    $page->call('renameAccountInline', $west->id, 'West campus')->call('moveAccountInline', $west->id, $this->eastA->id);
    $west = inContract($this->a, fn () => Account::query()->findOrFail($west->id));
    expect($west->name)->toBe('West campus')->and($west->parent_id)->toBe($this->eastA->id);

    $page->call('deactivateAccountInline', $west->id);
    expect(inContract($this->a, fn () => Account::query()->whereKey($west->id)->exists()))->toBeFalse();
});

it('refuses another contract’s account by id, and a person without the account permissions', function () {
    signedIn(accountsStaff());
    accountsEditor($this->a)->call('renameAccountInline', $this->eastB->id, 'Hacked');
    accountsEditor($this->a)->call('selectAccount', $this->eastB->id)->assertNotFound();
    expect(inContract($this->b, fn () => Account::query()->findOrFail($this->eastB->id)->name))->toBe('East B');

    $this->flushSession();
    signedIn(builderStaff());
    accountsEditor($this->a)->set('newAccountName', 'Sneaky')->call('addAccountInline')->assertForbidden();
    expect(inContract($this->a, fn () => Account::query()->where('name', 'Sneaky')->exists()))->toBeFalse();
});

it('shows an empty account name inline under the input, not as a toast', function () {
    signedIn(builderStaff(['Create:Account', 'ViewAny:Account']));
    $contract = Contract::factory()->create(['name' => 'Inline', 'status' => ContractStatus::Draft]);
    inContract($contract, fn () => Account::factory()->create(['name' => 'Head office']));

    Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'accounts')->set('newAccountName', '  ')->call('addAccountInline')
        ->assertHasErrors(['newAccountName'])->assertSee('Type a name for the account.')->assertNotNotified();
});

it('shows every permission ticked by default, saves a single change, and keeps it after a reload', function () {
    signedIn(builderStaff(['ViewAny:Account']));
    $contract = Contract::factory()->create(['name' => 'Ceiling', 'status' => ContractStatus::Draft]);
    $all = ClientPermissions::all();

    $page = Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'accounts')->assertSet('data.access_ceiling.permissions', $all);

    foreach ($all as $permission) {
        $kept = array_values(array_diff($all, [$permission]));
        $page->set('data.access_ceiling.permissions', $kept)->assertSet('status.access_ceiling.state', 'saved');
        $again = Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'accounts');
        expect($again->get('data.access_ceiling.permissions'))->toBe($kept);
        $page->set('data.access_ceiling.permissions', $all);
    }
});

it('saves the shown limits when Accounts opens, so the engine enforces what is shown', function () {
    signedIn(builderStaff(['ViewAny:Account']));
    $contract = Contract::factory()->create(['name' => 'Shown', 'status' => ContractStatus::Draft]);

    Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'accounts');

    $block = collect(ContractPart::query()->withoutGlobalScopes()->where('contract_id', $contract->id)->where('part', 'people_accounts')->firstOrFail()->blocks)->firstWhere('type', 'structure_limits');
    expect($block['data']['levels'])->toBe(2);
});
