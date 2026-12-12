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
    $page->call('addBlock', 'ordering', 'allowance');
    $lockedTypes = fn (string $part): array => (function () use ($part) {
        $name = ContractPartName::from($part);

        return collect($this->data[$part])->mapWithKeys(fn (array $item, string $key): array => [$item['type'] => $this->isLocked($name, $key)])->all();
    })->call($page->instance());

    expect($lockedTypes('payments'))->toBe(['who_pays' => true])
        ->and($lockedTypes('ordering')['allowance'])->toBeFalse();

    $page->set('data.payments', [])->call('savePart', 'payments')->assertNotified();
    expect(ContractPart::query()->where('part', 'payments')->first()->blocks)->not->toBe([]);
});

it('saves the open part and moves on to the next one', function () {
    signedIn($this->staff);
    completeContract($this->staff);

    focusBuilder($this->a)->call('saveAndContinue', 'basic_info')->assertRedirect(ContractBuilder::getUrl(['contract' => $this->a->slug, 'tab' => 'people_accounts']));
    focusBuilder($this->a)->call('saveAndContinue', 'invoices')->assertRedirect(ContractSetup::getUrl(['contract' => $this->a->slug, 'step' => 'publish']));
});

it('adds a typed field from the palette, refuses an unknown field type, and shows the part chips', function () {
    signedIn($this->staff);

    $page = focusBuilder($this->a)->assertSee('Pick list')->assertSee('Drag a block here, or click to choose')->call('addBlock', 'ordering', 'custom_fields', 'choice');
    $row = collect($page->get('data.ordering'))->first();
    expect($row['type'])->toBe('custom_fields')->and(array_values($row['data']['fields'])[0]['type'])->toBe('choice');
    focusBuilder($this->a)->call('addBlock', 'ordering', 'custom_fields', 'nope')->assertNotFound();
});

it('saves only the parts with unsaved edits, then goes to Publish, and can discard edits', function () {
    signedIn($this->staff);
    completeContract($this->staff);

    $page = focusBuilder($this->a)->call('addBlock', 'returns', 'custom_fields', 'text')->assertSet('editing.returns', true);
    $page->call('discardChanges')->assertSet('editing', []);
    focusBuilder($this->a)->call('saveAndContinue')->assertRedirect(ContractSetup::getUrl(['contract' => $this->a->slug, 'step' => 'publish']));
});
