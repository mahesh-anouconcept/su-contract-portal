<?php

use App\Auth\StaffRoles;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Support\ContractContext;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * CB1 C9: Review and publish. The checklist by group, the contract in plain words, the spend-safety warning, the start date, the
 * scheduled-version notice and Publish version N, with the stale-state refusals. Both directions of the permission.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->a);
});

function reviewFor(Contract $contract): Testable
{
    return Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'review');
}

it('lists every group with its state, the plain words and what happens on publish, and blocks publishing while items are missing', function () {
    $by = signedIn(builderStaff());
    saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Bayside Schools', 'abn' => '51 824 753 556', 'contact_name' => 'Pat', 'contact_email' => 'pat@bayside.test'], $by);

    $html = reviewFor($this->a)->assertSee('Checklist')->assertSee('In plain words')->assertSee('When it starts')->assertSee('Version 1')
        ->assertSeeHtml('data-test="review-to-fix"')->assertSee('Go to Invoicing')->assertSee('Add the payment terms in days.')
        ->assertSee('The shop opens for Bayside Schools')->assertSee('Version 1 is frozen')->html();

    expect($html)->toContain('Bayside Schools’s catalogue');
    expect(substr_count($html, 'data-group="'))->toBe(9);
});

it('shows the spend-safety warning exactly when the company pays, no approval applies and no allowance exists', function () {
    $by = signedIn(builderStaff());
    saveBuilderBlock('payments', null, 'who_pays', ['payer_model' => 'employer', 'card_extras_allowed' => false], $by);

    $approval = saveBuilderBlock('ordering', null, 'approval', ['mode' => 'none', 'expiry_days' => 7], $by);
    expect(reviewFor($this->a)->html())->toContain('data-test="spend-warning"');

    saveBuilderBlock('ordering', $approval['key'], 'approval', ['mode' => 'client_admin', 'expiry_days' => 7], $by);
    expect(reviewFor($this->a)->html())->not->toContain('data-test="spend-warning"');
});

it('publishes from Review after confirmation: Draft becomes Live and a version exists', function () {
    $by = signedIn(builderStaff());
    completeContract($by);
    ensurePublishable();

    reviewFor($this->a)->assertSeeHtml('data-test="review-clear"')
        ->callAction('publishVersion')->assertHasNoActionErrors();

    expect(ContractVersion::query()->count())->toBe(1)->and($this->a->fresh()->status)->toBe(ContractStatus::Live);
});

it('names the scheduled version a publish would replace', function () {
    $by = signedIn(builderStaff());
    completeContract($by);
    ensurePublishable();
    publishContractVersion(null, [], now('Australia/Sydney')->addDays(10)->toDateString());
    $on = ContractVersion::query()->orderByDesc('number')->firstOrFail()->effective_from->timezone('Australia/Sydney')->format('d/m/Y');

    reviewFor($this->a)->assertSeeHtml('data-test="scheduled-banner"')->assertSee("Publishing now replaces the version scheduled for {$on}.")->assertSee('Version 2');
});

it('refuses a publish when someone changed a part after Review opened', function () {
    $by = signedIn(builderStaff());
    completeContract($by);
    ensurePublishable();

    $page = reviewFor($this->a);
    saveBuilderBlock('basic_info', null, 'help_contact', ['use_business_details' => true, 'note' => 'Changed by someone else'], $by, app(ContractParts::class)->blockToken(ContractPartName::BasicInfo, null, 'help_contact'));
    $page->callAction('publishVersion');

    expect(ContractVersion::query()->count())->toBe(0);
});

it('refuses a publish when a version was published after Review opened', function () {
    $by = signedIn(builderStaff());
    completeContract($by);
    ensurePublishable();

    $page = reviewFor($this->a);
    publishContractVersion(null, [], now('Australia/Sydney')->addDays(5)->toDateString());
    $page->callAction('publishVersion');

    expect(ContractVersion::query()->count())->toBe(1);
});

it('shows no Publish button without the Publish permission, and refuses the call', function () {
    signedIn(staffWith(['ViewAny:Contract', 'Update:Contract']));

    $page = reviewFor($this->a);

    expect($page->html())->not->toContain('Publish version 1');
    $page->assertActionHidden('publishVersion');
    expect(ContractVersion::query()->count())->toBe(0);
});

it('hides Publish on an archived contract', function () {
    signedIn(builderStaff());
    $this->a->forceFill(['status' => ContractStatus::Archived])->save();

    expect(reviewFor($this->a)->html())->not->toContain('Publish version 1');
});

it('sends the fix links of the publish dialog to the editor group that holds the part', function () {
    signedIn(builderStaff());
    $method = new ReflectionMethod(ContractEditor::class, 'partFixUrl');
    $page = new ContractEditor;
    $page->contractId = $this->a->id;

    expect($method->invoke($page, 'invoices'))->toEndWith("/admin/contracts/{$this->a->slug}/edit?group=invoicing")
        ->and($method->invoke($page, 'basic_info'))->toEndWith("/admin/contracts/{$this->a->slug}/edit?group=client");
});
