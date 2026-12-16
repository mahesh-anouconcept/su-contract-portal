<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractPart;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * CB1 C8: group 9, Invoicing. The cycle, the recipient and the payment terms save to the draft block by block; the recipient and the
 * terms start empty (Review and publish lists them); grouping and the PO number are reserved cards with no setting.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
});

function invoicingEditor(Contract $contract): Testable
{
    return Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'invoicing');
}

it('shows the cycle, recipient and terms with nothing filled in, and the two reserved cards', function () {
    signedIn(builderStaff());

    invoicingEditor($this->a)->assertSee('Cycle, recipient and payment terms')->assertSee('Billing cycle')->assertSee('Payment terms')->assertSee('Invoice recipient email')->assertSee('Recipient name (optional)')
        ->assertSee('Required. There is no default; enter the terms agreed with this client.')->assertSee('Back: Returns')->assertSee('Next: Review and publish')
        ->assertSeeHtml('data-test="reserved-invoice-grouping"')->assertSeeHtml('data-test="reserved-po-number"')->assertSee('Coming later')->assertSee('Per contract')->assertSee('Entered per order');
    expect(invoicingEditor($this->a)->html())->toContain('disabled')->not->toContain('name="invoice_grouping"');
});

it('saves the block to the draft, audits it ', function () {
    signedIn(builderStaff());

    $page = invoicingEditor($this->a)->set('data.invoice_schedule.billing_cycle_days', 30)->assertSet('status.invoice_schedule.state', 'saved')
        ->set('data.invoice_schedule.recipient_email', 'accounts@bayside.test')->set('data.invoice_schedule.payment_terms_days', 14);

    $part = ContractPart::query()->where('part', 'invoices')->sole();
    expect($part->blocks[0]['data'])->toMatchArray(['billing_cycle_days' => 30, 'recipient_email' => 'accounts@bayside.test', 'payment_terms_days' => 14])
        ->and(Audit::query()->where('auditable_type', $part->getMorphClass())->count())->toBeGreaterThan(0);

    $page->set('data.invoice_schedule.recipient_email', 'not-an-email')->assertSet('status.invoice_schedule.state', 'not_saved');
});

it('offers no main-contact button while the contact email is empty', function () {
    signedIn(builderStaff());

    expect(invoicingEditor($this->a)->html())->not->toContain('data-test="use-main-contact"')->toContain('Required.');
});

it('offers the main contact as the recipient when there is one, and fills it on request', function () {
    signedIn(builderStaff());

    $page = Livewire::test(ContractEditor::class, ['contract' => $this->a->slug])->set('data.client_details.contact_email', 'pat@bayside.test')->call('goTo', 'invoicing');

    expect($page->html())->toContain('Use the client contact: pat@bayside.test');
    $page->assertSet('data.invoice_schedule.recipient_email', null)->call('useMainContact')->assertSet('data.invoice_schedule.recipient_email', 'pat@bayside.test');
    expect(ContractPart::query()->where('part', 'invoices')->sole()->blocks[0]['data']['recipient_email'])->toBe('pat@bayside.test');
});

it('lists the missing recipient and terms in Review and publish until they are filled', function () {
    signedIn(builderStaff());

    invoicingEditor($this->a)->call('goTo', 'review')->assertSee('Add the invoice recipient’s email.')->assertSee('Add the payment terms in days.')
        ->call('goTo', 'invoicing')->set('data.invoice_schedule.recipient_email', 'a@b.test')->set('data.invoice_schedule.payment_terms_days', 7)
        ->call('goTo', 'review')->assertDontSee('Add the invoice recipient’s email.')->assertDontSee('Add the payment terms in days.');
});

it('does not save for staff without Update:Contract', function () {
    signedIn(staffWith(['ViewAny:Contract']));

    invoicingEditor($this->a)->call('autosave', 'invoice_schedule')->assertForbidden();

    expect(ContractPart::query()->where('part', 'invoices')->exists())->toBeFalse();
});

it('refuses the main-contact fill from staff without Update:Contract', function () {
    signedIn(staffWith(['ViewAny:Contract']));

    invoicingEditor($this->a)->call('useMainContact')->assertForbidden();

    expect(ContractPart::query()->where('part', 'invoices')->exists())->toBeFalse();
});

it('refuses to edit the invoicing block of a contract the staff member may not see', function () {
    $other = Contract::factory()->create(['name' => 'Harbour Council']);
    $limited = limitedStaff(['ViewAny:Contract', 'Update:Contract'], [$this->a]);
    signedIn($limited);

    $this->get("/admin/contracts/{$other->slug}/edit?group=invoicing")->assertNotFound();
});

it('opens the cycle card with a red outline while a required field is empty, and not once it is filled', function () {
    signedIn(builderStaff());

    $page = invoicingEditor($this->a);
    expect($page->html())->toContain('ring-[#d92d20]')->toContain('Recipient name (optional)');

    $page->set('data.invoice_schedule.recipient_email', 'a@b.test')->set('data.invoice_schedule.payment_terms_days', 7);
    expect($page->html())->not->toContain('ring-[#d92d20]');
});

it('shows a plain error under the field and names the field in the left list', function () {
    signedIn(builderStaff());

    $page = invoicingEditor($this->a)->set('data.invoice_schedule.payment_terms_days', 500)
        ->assertHasErrors(['data.invoice_schedule.payment_terms_days'])->assertSee('Up to 120')->assertSee('Not saved: Payment terms');

    $page->set('data.invoice_schedule.payment_terms_days', 30)->assertHasNoErrors();
});
