<?php

use App\Enums\ContractPartName;
use App\Filament\Staff\Pages\ContractBuilder;
use App\Filament\Staff\Pages\ContractSetup;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha Schools']);
    app(ContractContext::class)->set($this->a);
    $this->staff = builderStaff();
});

function focusBuilder(Contract $contract)
{
    return Livewire::test(ContractBuilder::class, ['contract' => $contract->slug]);
}

it('shows the palette, the parts and the live preview with the flow summary', function () {
    signedIn($this->staff);
    completeContract($this->staff);

    focusBuilder($this->a)->assertSee('Add to the contract')->assertSee('Ready-made blocks')->assertSee('Live preview')->assertSee('How this contract works')
        ->assertSee('Their allowance pays first')->assertSee('Contract rules');
});

it('adds a block from the palette to its part, refuses a second one-only block, and saves nothing until the part is saved', function () {
    signedIn($this->staff);

    $page = focusBuilder($this->a)->call('addBlock', 'payments', 'who_pays')->assertNotified('Added to Payments');
    expect(collect($page->get('data.payments'))->pluck('type')->all())->toBe(['who_pays']);
    $page->call('addBlock', 'payments', 'who_pays')->assertNotified('Already there');
    expect(ContractPart::query()->count())->toBe(0);
});

it('refuses an unknown part or block type, and a person who may not edit', function () {
    signedIn($this->staff);
    focusBuilder($this->a)->call('addBlock', 'secrets', 'who_pays')->assertNotFound();
    focusBuilder($this->a)->call('addBlock', 'payments', 'nope')->assertNotFound();

    signedIn(staffWith(['ViewAny:Contract']));
    focusBuilder($this->a)->call('addBlock', 'payments', 'who_pays')->assertForbidden();
});

it('locks required blocks: no remove button, and the server refuses a save that drops one', function () {
    signedIn($this->staff);
    completeContract($this->staff);
    $page = focusBuilder($this->a);
    $key = collect($page->get('data.payments'))->keys()->first();

    $locked = fn (string $part, string $item): bool => (fn () => $this->isLocked(ContractPartName::from($part), $item))->call($page->instance());
    $optional = collect($page->get('data.ordering'))->filter(fn (array $item) => $item['type'] === 'who_can_order')->keys()->first();
    expect($locked('payments', $key))->toBeTrue()->and($locked('ordering', $optional))->toBeFalse();

    $page->set('data.payments', [])->call('savePart', 'payments')->assertNotified('Not changed');
    expect(ContractPart::query()->where('part', 'payments')->first()->blocks)->not->toBe([]);
});

it('saves the open part and moves on to the next one', function () {
    signedIn($this->staff);
    completeContract($this->staff);

    focusBuilder($this->a)->call('saveAndContinue', 'basic_info')->assertRedirect(ContractBuilder::getUrl(['contract' => $this->a->slug, 'tab' => 'people_accounts']));
    focusBuilder($this->a)->call('saveAndContinue', 'invoices')->assertRedirect(ContractSetup::getUrl(['contract' => $this->a->slug, 'step' => 'publish']));
});
