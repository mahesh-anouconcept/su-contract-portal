<?php

use App\Allowances\AllowanceRules;
use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\AllowanceGroup;
use App\Models\AllowanceRule;
use App\Models\Contract;
use App\Models\ContractPart;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

/*
 * CB1 group 5, Ordering (Figma B-08): who can order, approvals, allowance terms and checkout fields are rule blocks that
 * autosave to the draft; the allowance groups and entitlements are live data written through AllowanceRules.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Harbour Council', 'client_name' => 'Harbour Council', 'status' => ContractStatus::Draft]);
});

function orderingGroup(Contract $contract, string $name, Staff $by): AllowanceGroup
{
    return inContract($contract, fn () => app(AllowanceRules::class)->saveGroup(null, $name, [], $by));
}

function orderingEditor(Contract $contract): Testable
{
    return Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'ordering');
}

function orderingStaff(array $extra = []): Staff
{
    return builderStaff($extra);
}

function storedOrderingBlock(string $type): array
{
    return collect(ContractPart::query()->where('part', 'ordering')->firstOrFail()->blocks)->firstWhere('type', $type);
}

it('shows the five cards, the blocks to come and the footer, with no link to the old editor and nothing of another contract', function () {
    $staff = signedIn(orderingStaff());
    orderingGroup($this->b, 'Harbour tops', $staff);

    orderingEditor($this->a)->assertSee('Who can order')->assertSee('Approvals')->assertSee('Allowance terms')->assertSee('Allowance groups and entitlements')->assertSee('Checkout fields')
        ->assertSeeHtml('data-test="entitlements"')->assertSee('Replacement period per group')->assertSee('Notifications')->assertSee('Back: Catalogue and pricing')->assertSee('Next: Payment')
        ->assertDontSee('Open the current editor')->assertDontSee('Harbour tops');
});

it('autosaves the ordering rule blocks to the draft and refuses a bad value', function () {
    signedIn(orderingStaff());

    $page = orderingEditor($this->a)->set('data.who_can_order.who_orders', 'people')->assertSet('status.who_can_order.state', 'saved')
        ->set('data.approval.mode', 'su')->assertSet('status.approval.state', 'saved')
        ->set('data.allowance.cover_days', 30)->assertSet('status.allowance.state', 'saved');
    expect(storedOrderingBlock('who_can_order')['data']['who_orders'])->toBe('people')->and(storedOrderingBlock('approval')['data']['mode'])->toBe('su')->and(storedOrderingBlock('allowance')['data']['cover_days'])->toBe(30);

    $page->set('data.approval.expiry_days', 500)->assertSet('status.approval.state', 'not_saved');
});

it('adds a group and an entitlement inline, shows them, and removes the entitlement', function () {
    signedIn(orderingStaff());

    $page = orderingEditor($this->a)->set('newGroupName', 'Tops')->call('addAllowanceGroupInline')->assertHasNoErrors()->assertSet('newGroupName', '');
    $group = inContract($this->a, fn () => AllowanceGroup::query()->where('name', 'Tops')->firstOrFail());

    $page->set('ruleGroup', $group->id)->set('ruleDepartment', 'Teaching')->set('ruleEmployment', 'Full time')->set('ruleStarter', '5')->set('ruleReplacement', '2')->call('addAllowanceRuleInline')->assertHasNoErrors()
        ->assertSee('Teaching · Full time')->assertSee('5 items')->assertSee('2 items');
    expect(inContract($this->a, fn () => AllowanceRule::query()->where('allowance_group_id', $group->id)->count()))->toBe(2);

    $key = 'Teaching|Full time||';
    $page->call('removeAllowanceRule', $group->id, $key)->assertDontSee('Teaching · Full time');
    expect(inContract($this->a, fn () => AllowanceRule::query()->count()))->toBe(0);
});

it('refuses another contract’s group, a missing amount, and staff without the set-up permission', function () {
    $staff = signedIn(orderingStaff());
    $groupB = orderingGroup($this->b, 'Harbour tops', $staff);

    orderingEditor($this->a)->set('ruleGroup', $groupB->id)->set('ruleStarter', '3')->call('addAllowanceRuleInline')->assertNotFound();
    orderingEditor($this->a)->call('removeAllowanceRule', $groupB->id, '|||')->assertNotFound();
    expect(inContract($this->b, fn () => AllowanceRule::query()->count()))->toBe(0);

    $mine = orderingGroup($this->a, 'Tops', $staff);
    orderingEditor($this->a)->set('ruleGroup', $mine->id)->call('addAllowanceRuleInline')->assertHasErrors('ruleStarter');

    $this->flushSession();
    signedIn(staffWith(['ViewAny:Contract']));
    orderingEditor($this->a)->set('newGroupName', 'Sneaky')->call('addAllowanceGroupInline')->assertForbidden();
    expect(inContract($this->a, fn () => AllowanceGroup::query()->where('name', 'Sneaky')->exists()))->toBeFalse();
});

it('presents the ordering controls as the frame does: radio cards, one approval select, one row of allowance terms', function () {
    signedIn(orderingStaff());

    orderingEditor($this->a)->assertSeeHtml('data-test="who-orders-cards"')->assertSee('People order for themselves')->assertSee('Admins may also order for others')->assertSee('Approval rule')
        ->assertSee('Resets on')->assertSee('Start anniversary')->assertSee('Days of grace after a reset.')->assertSee('Add field')->assertDontSee('Add a field');

    orderingEditor($this->a)->set('data.approval.mode', 'none')->assertSet('status.approval.state', 'saved')->assertDontSee('Request expires after (days)')
        ->set('data.approval.mode', 'su')->assertSee('Request expires after (days)');
    orderingEditor($this->a)->set('data.allowance.reset_basis', 'fixed_date')->assertSee('Fixed reset date');
});

it('adds, edits, reorders and removes a checkout field inline, saving to the draft', function () {
    signedIn(orderingStaff());

    $page = orderingEditor($this->a)->call('addCheckoutField')->assertSeeHtml('data-test="checkout-field-form"');
    $page->set('fieldForm.label', 'Cost centre')->set('fieldForm.type', 'text')->set('fieldForm.filled_by', 'orderer')->set('fieldForm.shows_on', ['order_form'])->call('saveCheckoutField')
        ->assertSet('editingField', null)->assertSee('Cost centre')->assertSee('optional')->assertSee('filled by the person ordering');
    expect(storedOrderingBlock('custom_fields')['data']['fields'])->toHaveCount(1);

    $page->call('addCheckoutField')->set('fieldForm.label', 'PO number')->set('fieldForm.filled_by', 'orderer')->call('saveCheckoutField');
    $page->call('moveCheckoutField', 1, 0);
    expect(storedOrderingBlock('custom_fields')['data']['fields'][0]['label'])->toBe('PO number');

    $page->call('editCheckoutField', 0)->set('fieldForm.required', true)->call('saveCheckoutField')->assertSee('required');
    $page->call('removeCheckoutField', 0);
    expect(storedOrderingBlock('custom_fields')['data']['fields'])->toHaveCount(1);
});

it('keeps a bad checkout field open and unsaved, and refuses it without the permission or outside the group', function () {
    signedIn(orderingStaff());
    orderingEditor($this->a)->call('addCheckoutField')->set('fieldForm.label', '')->call('saveCheckoutField')->assertSet('status.custom_fields.state', 'not_saved')->assertSet('editingField', 0);
    expect(ContractPart::query()->where('part', 'ordering')->exists() ? count(storedOrderingBlock('custom_fields')['data']['fields'] ?? []) : 0)->toBe(0);

    Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'client')->call('addCheckoutField')->assertNotFound();

    $this->flushSession();
    signedIn(staffWith(['ViewAny:Contract']));
    orderingEditor($this->a)->call('addCheckoutField')->set('fieldForm.label', 'Sneaky')->call('saveCheckoutField')->assertForbidden();
});

it('uses Filament’s own sortable for the checkout fields, not the Alpine sort plugin that is not installed', function () {
    signedIn(builderStaff());
    $html = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'ordering')->html();

    expect($html)->not->toContain('x-sort=')->not->toContain('x-sort:');
});

it('offers department and employment type as selects fed from the People lists, in a two-line row', function () {
    signedIn(orderingStaff());

    $page = orderingEditor($this->a)->set('newGroupName', 'Tops')->call('addAllowanceGroupInline');
    $html = $page->html();

    expect($html)->toMatch('/<select[^>]*aria-label="Department"/')->toMatch('/<select[^>]*aria-label="Employment type"/')->toContain('Items each period')->not->toContain('list="allowance-departments"');
});
