<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Account;
use App\Models\Contract;
use Filament\Facades\Filament;
use Livewire\Livewire;

/* CB1 group 10, Review and publish (Figma B-14) and the real group statuses in the left list. */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
});

it('shows each group with its real state: not started, an empty field named, or a count', function () {
    signedIn(builderStaff());

    $page = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->assertSeeHtml('data-state="not_started"')->assertDontSee('Done');
    $page->call('goTo', 'payment')->call('autosave', 'who_pays')->assertSeeHtml('data-test="nav-summary-payment"');
    expect($page->html())->not->toContain('data-state="done"');

    $page->call('goTo', 'invoicing')->set('data.invoice_schedule.billing_cycle_days', 30)->set('data.invoice_schedule.payment_terms_days', 7);
    expect($page->html())->toContain('Recipient email is empty');
});

it('lists the group state with an amber warning for a group that blocks publish', function () {
    signedIn(builderStaff());

    $page = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'invoicing')->set('data.invoice_schedule.billing_cycle_days', 30);

    expect($page->html())->toContain('data-state="needs_work"')->toContain('2 required items');
});

it('shows Review and publish as the last step with the checklist, Back: Invoicing and no Next', function () {
    signedIn(builderStaff());

    Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'review')->assertSee('LAST STEP')->assertSee('Check everything in plain words, choose when it starts, then publish.')
        ->assertSee('Checklist')->assertSee('to fix')->assertSee('In plain words')->assertSee('When it starts')->assertSee('Back: Invoicing')->assertSee('The draft is saved. You can publish later.')
        ->assertSee('to publish.')->assertDontSeeHtml('data-test="next"');
});

it('renders the review page of a finished contract with the plain lines and counts only its own products', function () {
    $by = signedIn(builderStaff());
    $other = Contract::factory()->create(['name' => 'Harbour Council']);
    inContract($other, function () {
        builderProduct('Their jacket');
        builderProduct('Their scrubs');
    });
    inContract($this->a, function () use ($by) {
        completeContract($by);
        builderProduct('Our jacket');
    });

    $this->get("/admin/contracts/{$this->a->slug}/edit?group=review")->assertOk()->assertSee('1 product')->assertDontSee('3 products')->assertDontSee('2 products');
    $page = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'review');
    $page->assertSee('days')->assertSee('Every ')->assertSee('1 product');
});

it('says each finished group in plain words: accounts, people, delivery, the allowance and the returns', function () {
    $by = signedIn(builderStaff());
    inContract($this->a, function () use ($by) {
        completeContract($by);
        builderProduct('Our jacket');
        allowanceGroup('Teachers', [], [['kind' => 'starter', 'quantity' => 4], ['kind' => 'replacement', 'quantity' => 3]]);
        clientMember(Account::factory()->create(['name' => 'Head office']), null, mainAdmin: true);
    });

    $html = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->call('goTo', 'review')->html();

    expect($html)->toContain('1 head office')->toContain('within limits')->toContain('1 person · 0 invites held')->toContain('To each person’s branch')
        ->toContain('Teachers get 4 starter items, then 3 a year from their start anniversary.')->toContain('Items can be returned within ')->toContain(' days for ');
});
