<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Contract;
use App\Models\ContractPart;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * CB1 group 6, Payment (Figma B-09): who pays (required, no answer until one is chosen) and the card for extras are two
 * cards on one rule block, saved to the draft.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Harbour Council', 'client_name' => 'Harbour Council', 'status' => ContractStatus::Draft]);
});

function paymentEditor(Contract $contract): Testable
{
    return Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'payment');
}

function storedPayer(Contract $contract): ?array
{
    $part = ContractPart::query()->withoutGlobalScopes()->where('contract_id', $contract->id)->where('part', 'payments')->first();

    return $part === null ? null : collect($part->blocks)->firstWhere('type', 'who_pays')['data'] ?? null;
}

it('shows no answer until one is chosen, with the cards, the notes and the footer', function () {
    signedIn(builderStaff());

    paymentEditor($this->a)->assertSeeHtml('data-test="who-pays-cards"')->assertSeeHtml('data-test="badge-not-chosen"')->assertSee('Choose who pays. Publish stays blocked until you do.')
        ->assertSee('Every line is invoiced to Bayside Schools on the billing cycle.')->assertSee('Allowance first, then the person pays by card')->assertSee('Card for extras')->assertSee('Allow card payments for extras')
        ->assertSee('Back: Ordering')->assertSee('Next: Delivery')->assertDontSee('Open the current editor')->assertDontSee('Harbour');
});

it('autosaves the payer and the card setting to the draft of this contract only', function () {
    signedIn(builderStaff());

    $page = paymentEditor($this->a)->set('data.who_pays.payer_model', 'employer')->assertSet('status.who_pays.state', 'saved')->assertDontSee('Choose who pays. Publish stays blocked until you do.');
    expect(storedPayer($this->a))->toMatchArray(['payer_model' => 'employer', 'card_extras_allowed' => true]);

    $page->call('toggleCardExtras')->assertSet('status.who_pays.state', 'saved');
    expect(storedPayer($this->a)['card_extras_allowed'])->toBeFalse()->and(storedPayer($this->b))->toBeNull();

    paymentEditor($this->b)->assertSeeHtml('data-test="badge-not-chosen"');
});

it('refuses an unknown payer, and the card setting before a payer is chosen', function () {
    signedIn(builderStaff());

    paymentEditor($this->a)->set('data.who_pays.payer_model', 'nobody')->assertSet('status.who_pays.state', 'not_saved');
    paymentEditor($this->a)->call('toggleCardExtras')->assertSet('status.who_pays.state', 'not_saved');
    expect(storedPayer($this->a))->toBeNull();
});

it('refuses staff who may not update the contract, and the block outside its group', function () {
    signedIn(staffWith(['ViewAny:Contract']));
    paymentEditor($this->a)->set('data.who_pays.payer_model', 'employer')->assertForbidden();
    expect(storedPayer($this->a))->toBeNull();

    $this->flushSession();
    signedIn(builderStaff());
    Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'delivery')->call('autosave', 'who_pays')->assertNotFound();
});

it('never blocks the step for any payer, and shows the card-for-extras note that fits', function (string $payer, string $note, bool $toggleShown) {
    signedIn(builderStaff());

    $page = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'payment')->assertSee('No effect until you choose who pays');
    $page->set('data.who_pays.payer_model', $payer)->assertSet('status.who_pays.state', 'saved')->call('$refresh')->assertSee($note)->assertDontSee('No effect until you choose who pays');
    expect(str_contains($page->html(), 'data-test="card-extras-toggle"'))->toBe($toggleShown);

    if ($toggleShown) {
        $page->call('toggleCardExtras')->assertSet('status.who_pays.state', 'saved')->call('toggleCardExtras')->assertSet('status.who_pays.state', 'saved');
    }
})->with([
    ['person', 'every line is already paid by card', false],
    ['employer', 'nobody pays by card', false],
    ['allowance', 'Off: an order past the allowance is refused', true],
]);
