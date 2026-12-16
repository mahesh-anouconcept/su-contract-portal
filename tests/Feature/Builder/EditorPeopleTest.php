<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\Membership;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

/*
 * CB1 group 3, People (Figma B-06): the staff-details lists are a rule block that autosaves to the draft; the people card
 * and the user limits are live data. Adding a person is one inline row, through the audited invitation service.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Harbour Council', 'client_name' => 'Harbour Council', 'status' => ContractStatus::Draft]);
    [$this->headA, $this->roleA] = inContract($this->a, fn () => [Account::factory()->create(['name' => 'Head office']), ClientRole::factory()->create(['name' => 'Branch manager', 'level' => 50])]);
    $this->headB = inContract($this->b, fn () => Account::factory()->create(['name' => 'Harbour head office']));
});

function peopleEditor(Contract $contract): Testable
{
    return Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'people');
}

function peopleStaff(array $extra = []): Staff
{
    return builderStaff(['ViewAny:Membership', 'Create:Membership', 'ViewAny:Account', ...$extra]);
}

it('shows the lists, the people card with the held banner, the user limits and no link to the old editor', function () {
    signedIn(peopleStaff());

    peopleEditor($this->a)->assertSeeHtml('data-test="staff-list-departments"')->assertSeeHtml('data-test="people-invite"')->assertSeeHtml('data-test="user-limits"')
        ->assertSee('Staff details to collect')->assertSee('Import spreadsheet')->assertSee('Add people')->assertSee('Back: Accounts and access')->assertSee('Next: Catalogue and pricing')
        ->assertSeeHtml('data-test="invites-held"')->assertDontSee('Open the current editor')->assertDontSee('Harbour');
});

it('autosaves the staff lists to the draft and refuses a repeated value', function () {
    signedIn(peopleStaff());

    $page = peopleEditor($this->a)->set('data.staff_details.departments', ['Teaching', 'Grounds'])->assertSet('status.staff_details.state', 'saved');
    $block = collect(ContractPart::query()->where('part', 'people_accounts')->firstOrFail()->blocks)->firstWhere('type', 'staff_details');
    expect($block['data']['departments'])->toBe(['Teaching', 'Grounds']);

    $page->set('data.staff_details.job_titles', ['Teacher', 'teacher'])->assertSet('status.staff_details.state', 'not_saved');
});

it('adds a person from the inline row, held until publish, and lists them', function () {
    signedIn(peopleStaff());

    peopleEditor($this->a)->set('newPersonName', 'Mia Chen')->set('newPersonEmail', 'mia@example.test')->set('newPersonAccount', $this->headA->id)->set('newPersonRole', (string) $this->roleA->id)
        ->call('addPersonInline')->assertHasNoErrors()->assertSet('newPersonName', '')->assertSee('Mia Chen');

    $person = inContract($this->a, fn () => Membership::query()->with('user')->get()->first(fn ($m) => $m->user?->email === 'mia@example.test'));
    expect($person)->not->toBeNull()->and($person->account_id)->toBe($this->headA->id);
});

it('refuses another contract’s account or role, bad input, and a person without the invite permission', function () {
    signedIn(peopleStaff());
    $page = peopleEditor($this->a)->set('newPersonName', 'Sneaky')->set('newPersonEmail', 'sneaky@example.test')->set('newPersonRole', (string) $this->roleA->id);

    $page->set('newPersonAccount', $this->headB->id)->call('addPersonInline')->assertHasErrors('newPersonAccount');
    $page->set('newPersonAccount', $this->headA->id)->set('newPersonEmail', 'not-an-email')->call('addPersonInline')->assertHasErrors('newPersonEmail');
    expect(inContract($this->a, fn () => Membership::query()->count()))->toBe(0);

    $this->flushSession();
    signedIn(builderStaff(['ViewAny:Membership']));
    peopleEditor($this->a)->set('newPersonName', 'Sneaky')->set('newPersonEmail', 'sneaky@example.test')->set('newPersonAccount', $this->headA->id)->set('newPersonRole', (string) $this->roleA->id)
        ->call('addPersonInline')->assertForbidden();
    expect(inContract($this->a, fn () => Membership::query()->count()))->toBe(0);
});

it('shows only this contract’s people and hides names from staff without the directory permission', function () {
    signedIn(peopleStaff());
    $page = peopleEditor($this->a)->set('newPersonName', 'Mia Chen')->set('newPersonEmail', 'mia@example.test')->set('newPersonAccount', $this->headA->id)->set('newPersonRole', (string) $this->roleA->id)->call('addPersonInline');
    $page->assertSee('Mia Chen');
    peopleEditor($this->b)->assertDontSee('Mia Chen');

    $this->flushSession();
    signedIn(builderStaff(['Create:Membership']));
    peopleEditor($this->a)->assertDontSee('Mia Chen')->assertSee('Names and emails need');
});

it('keeps a closed staff-details row to one line: no grid gap is reserved around the hidden Edit list input', function () {
    signedIn(builderStaff());
    $contract = Contract::factory()->create(['name' => 'Gapless']);

    $html = Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'people')->html();
    $card = substr($html, strpos($html, 'data-test="staff-list-'), 6000);

    expect(substr_count($card, 'fi-sc-has-gap'))->toBe(0);
});
