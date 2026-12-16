<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Account;
use App\Models\Contract;
use App\Models\ContractPart;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * CB1 group 7, Delivery (Figma B-10): the delivery choices are a required rule block that autosaves; the account addresses are
 * live data shown read only. "Head office" as a default and Freight are placeholders.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Harbour Council', 'client_name' => 'Harbour Council', 'status' => ContractStatus::Draft]);
    inContract($this->a, function () {
        $head = Account::factory()->create(['name' => 'Bayside head office']);
        Account::factory()->create(['name' => 'Junior campus', 'parent_id' => $head->id]);
    });
    inContract($this->b, fn () => Account::factory()->create(['name' => 'Harbour head office']));
});

function deliveryEditor(Contract $contract): Testable
{
    return Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'delivery');
}

function storedDelivery(Contract $contract): ?array
{
    $part = ContractPart::query()->withoutGlobalScopes()->where('contract_id', $contract->id)->where('part', 'delivery')->first();

    return $part === null ? null : collect($part->blocks)->firstWhere('type', 'delivery')['data'] ?? null;
}

it('shows the choices, the addresses of this contract only, the freight placeholder and the footer', function () {
    signedIn(builderStaff(['ViewAny:Account']));

    deliveryEditor($this->a)->assertSee('Delivery choices and default')->assertSee('Allow home delivery')->assertSee('The person’s campus')->assertSeeHtml('data-test="placeholder-head-office-default"')
        ->assertSee('Account and campus addresses')->assertSee('Junior campus')->assertSee('Freight')->assertSee('Coming later · B4c')->assertSee('Back: Payment')->assertSee('Next: Returns')
        ->assertDontSee('Harbour head office')->assertDontSee('Open the current editor')->assertDontSeeHtml('data-test="home-delivery-preview"');
});

it('turns home delivery on and off, saving to the draft, and keeps a valid default', function () {
    signedIn(builderStaff(['ViewAny:Account']));

    $page = deliveryEditor($this->a)->call('setHomeDelivery', true)->assertSet('status.delivery.state', 'saved')->assertSeeHtml('data-test="home-delivery-preview"')->assertSee('Changed from default');
    expect(storedDelivery($this->a)['destinations'])->toContain('person')->and(storedDelivery($this->b))->toBeNull();

    $page->set('data.delivery.default_destination', 'person')->assertSet('status.delivery.state', 'saved');
    $page->call('setHomeDelivery', false)->assertSet('status.delivery.state', 'saved');
    expect(storedDelivery($this->a))->toMatchArray(['default_destination' => 'branch'])->and(storedDelivery($this->a)['destinations'])->not->toContain('person');
});

it('refuses a default that is not one of the places, the block outside its group, and staff without the permission', function () {
    signedIn(builderStaff());
    deliveryEditor($this->a)->set('data.delivery.default_destination', 'person')->assertSet('status.delivery.state', 'not_saved');
    expect(storedDelivery($this->a))->toBeNull();

    Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'payment')->call('setHomeDelivery', true)->assertNotFound();

    $this->flushSession();
    signedIn(staffWith(['ViewAny:Contract']));
    deliveryEditor($this->a)->call('setHomeDelivery', true)->assertForbidden();
    expect(storedDelivery($this->a))->toBeNull();
});

it('shows the head office default as a disabled placeholder that saves nothing', function () {
    signedIn(builderStaff());
    $html = deliveryEditor($this->a)->html();
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $node = (new DOMXPath($document))->query('//*[@data-test="placeholder-head-office-default"]')->item(0);
    $markup = $document->saveHTML($node);

    expect($markup)->toContain('Coming later')->toContain('disabled')->not->toContain('wire:model')->not->toContain('wire:click');
});

it('shows the stored default destination as selected when the page loads', function () {
    signedIn(builderStaff());

    $html = deliveryEditor($this->a)->html();

    expect(preg_match('/<input[^>]*value="branch"[^>]*checked[^>]*>|<input[^>]*checked[^>]*value="branch"[^>]*>/', $html))->toBe(1);
});
