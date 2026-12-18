<?php

use App\Auth\ClientAccessRefused;
use App\ContractEngine\AccountsRefused;
use App\Enums\ContractPartName;
use App\Exceptions\Refusal;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractBuilder;
use App\Filament\Staff\Pages\ContractSetup;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use Filament\Facades\Filament;
use Livewire\Livewire;

const LIMIT_UI_STAFF = ['ViewAny:Contract', 'Update:Contract', 'Publish:Contract', 'ViewAny:Account', 'Update:Account', 'Create:Account', 'Create:Membership', 'ViewAny:Membership'];

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha Schools']);
    $this->b = Contract::factory()->create(['name' => 'Bravo Hotels']);
    inContract($this->a, function () {
        ClientRole::factory()->create(['name' => 'User', 'level' => 10]);
        $head = Account::factory()->create(['name' => 'Head office']);
        Account::factory()->create(['name' => 'East', 'parent_id' => $head->id]);
        $this->east = Account::query()->where('name', 'East')->first();
    });
    signedIn(staffWith(LIMIT_UI_STAFF));
});

function peopleStep(Contract $contract)
{
    return Livewire::withQueryParams(['step' => 'people'])->test(ContractSetup::class, ['contract' => $contract->slug]);
}

it('says nothing about limits when the contract has none', function () {
    peopleStep($this->a)->assertDontSee('limit reached')->assertDontSeeHtml('data-test="limit-hint"')->assertDontSeeHtml('data-test="import-disabled"');
});

it('shows the hint below the limits', function () {
    inContract($this->a, function () {
        seat($this->east);
        setLimits(['max_users' => 5, 'max_branches' => 3]);
    });

    peopleStep($this->a)->assertSee('1 of 5 users · 1 of 3 branches')->assertDontSeeHtml('data-test="limit-reached"');
});

it('disables Import people and Invite at the user limit, with the message and a Change limits link', function () {
    inContract($this->a, function () {
        seat($this->east);
        setLimits(['max_users' => 1]);
    });

    peopleStep($this->a)
        ->assertSee('User limit reached')
        ->assertSee('This contract allows 1 users. Raise the limit in the contract rules.')
        ->assertSee('Change limits')
        ->assertSeeHtml('data-test="import-disabled"')
        ->assertSee('Invites are paused. The contract is at its 1 user limit.')
        ->assertDontSeeHtml('data-test="add-disabled"')
        ->assertSeeHtml(ContractBlueprint::urlFor($this->a->slug, 'people_accounts'));
});

it('keeps Add account on until the branch limit is reached, then disables it', function () {
    inContract($this->a, fn () => setLimits(['max_branches' => 2]));
    peopleStep($this->a)->assertDontSeeHtml('data-test="add-disabled"');

    inContract($this->a, function () {
        Account::factory()->create(['name' => 'West', 'parent_id' => Account::query()->whereNull('parent_id')->value('id')]);
    });

    peopleStep($this->a)->assertSee('Branch limit reached')->assertSeeHtml('data-test="add-disabled"')->assertDontSeeHtml('data-test="import-disabled"');
});

it('never counts the other contract on this screen', function () {
    inContract($this->b, function () {
        $head = Account::factory()->create(['name' => 'Head office']);
        seat($head);
        seat($head);
        setLimits(['max_users' => 1]);
    });
    inContract($this->a, fn () => setLimits(['max_users' => 5]));

    peopleStep($this->a)->assertSee('0 of 5 users')->assertDontSee('limit reached');
});

it('draws the block card and the “What the client sees” panel in the builder', function () {
    inContract($this->a, fn () => setLimits(['levels' => 4, 'level_names' => ['Head office', 'Region', 'Branch', 'Site'], 'max_branches' => 10, 'max_users' => 50, 'max_users_per_branch' => 25]));

    Livewire::test(ContractBuilder::class, ['contract' => $this->a->slug])
        ->assertSee('Structure and limits')
        ->assertSee('What Alpha Schools sees')
        ->assertSee('The whole contract holds up to 50 users.')
        ->assertSee('One branch can hold up to 25 users.')
        ->assertSee('Region');
});

it('keeps its refusals plain and marked as refusals', function () {
    expect(new ClientAccessRefused('x'))->toBeInstanceOf(Refusal::class)->and(new AccountsRefused('x'))->toBeInstanceOf(Refusal::class)
        ->and(ContractPartName::PeopleAccounts->value)->toBe('people_accounts');
});
