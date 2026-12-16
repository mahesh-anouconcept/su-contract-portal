<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Contract;
use App\Models\ContractPart;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/* CB1 group 8, Returns (Figma B-11): the return window and the reasons are one required rule block that autosaves. */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Harbour Council', 'client_name' => 'Harbour Council', 'status' => ContractStatus::Draft]);
});

function returnsEditor(Contract $contract): Testable
{
    return Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'returns');
}

function storedReturns(Contract $contract): ?array
{
    $part = ContractPart::query()->withoutGlobalScopes()->where('contract_id', $contract->id)->where('part', 'returns')->first();

    return $part === null ? null : collect($part->blocks)->firstWhere('type', 'returns')['data'] ?? null;
}

it('shows the window, the reasons, the notes, the blocks to come and the footer', function () {
    signedIn(builderStaff());

    returnsEditor($this->a)->assertSee('Window and reasons')->assertSee('Return window')->assertSee('Counted from delivery.')->assertSeeHtml('data-test="return-reasons"')->assertSee('Wrong size')
        ->assertSee('Refund, restock and allowance release happen on the Returns desk.')->assertSee('Size exchanges')->assertSee('Coming later · G8')->assertSee('Fixed return-reason types')
        ->assertSee('Back: Delivery')->assertSee('Next: Invoicing')->assertDontSee('Open the current editor');
});

it('autosaves the window and the reasons to this contract’s draft only', function () {
    signedIn(builderStaff());

    $page = returnsEditor($this->a)->set('data.returns.return_days', 14)->assertSet('status.returns.state', 'saved');
    expect(storedReturns($this->a)['return_days'])->toBe(14)->and(storedReturns($this->b))->toBeNull();

    $page->set('newReason', 'Not as described')->call('addReturnReason')->assertSet('newReason', '')->assertSee('Not as described');
    expect(storedReturns($this->a)['reasons'])->toContain('Not as described');

    $page->call('removeReturnReason', 0);
    expect(storedReturns($this->a)['reasons'])->not->toContain('Wrong size');
});

it('refuses a window out of range, a repeated reason, removing the last reason, outside the group, and without permission', function () {
    signedIn(builderStaff());

    returnsEditor($this->a)->set('data.returns.return_days', 999)->assertSet('status.returns.state', 'not_saved');
    returnsEditor($this->a)->set('data.returns.return_days', 30)->set('newReason', 'wrong size')->call('addReturnReason')->assertSet('status.returns.state', 'not_saved')->assertSet('newReason', 'wrong size');

    returnsEditor($this->a)->call('removeReturnReason', 0)->call('removeReturnReason', 0)->assertSet('status.returns.state', 'not_saved');
    expect(storedReturns($this->a)['reasons'])->toBe(['Faulty item']);

    Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'delivery')->call('addReturnReason')->assertNotFound();

    $this->flushSession();
    signedIn(staffWith(['ViewAny:Contract']));
    returnsEditor($this->a)->set('data.returns.return_days', 10)->assertForbidden();
});

it('shows the dollar allowances and the home address link as placeholders only', function () {
    signedIn(builderStaff());

    Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'ordering')->assertSee('Dollar allowances')->assertSee('Give each person a spend amount instead of an item count.');
    Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'delivery')->call('setHomeDelivery', true)->assertSeeHtml('data-test="preview-add-home-address"');
});

it('allows a window of 0 as "no returns" and says so in the summary', function () {
    signedIn(builderStaff());

    returnsEditor($this->a)->set('data.returns.return_days', 0)->assertSet('status.returns.state', 'saved')->assertSee('0 means no returns')->assertSee('No returns');
    expect(storedReturns($this->a)['return_days'])->toBe(0);
});
