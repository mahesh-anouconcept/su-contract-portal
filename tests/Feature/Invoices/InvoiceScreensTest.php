<?php

use App\Auth\ClientPermissions as P;
use App\Filament\Client\Pages\ContractInvoices;
use App\Filament\Staff\Pages\BusinessDetailsPage;
use App\Filament\Staff\Pages\InvoiceRecord;
use App\Filament\Staff\Pages\InvoicesPage;
use App\Invoicing\InvoicePayments;
use App\Invoicing\InvoiceSender;
use App\Invoicing\InvoiceVoids;
use App\Models\BusinessDetails;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * Task 15: the staff and client screens. Two client worlds, each with a draft and a sent invoice.
 * Staff limited to contract A never reach contract B's invoices, PDFs or payments, by list, id or action.
 */

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    businessDetails();
    $this->b = invoiceWorld(14);
    $this->bSent = asStaffSend(draftFor($this->b));
    $this->bSentId = $this->bSent->id;
    $this->a = invoiceWorld(14);
    $this->aSent = asStaffSend(draftFor($this->a));
    inContract($this->a['contract'], function () {
        $second = orderUnderCycle($this->a['world'], 14);
        deliverOrder($second, $this->a['contract']);
        setLine(lineIdOf($second), ['shipped' => 1]);
        runBilling();
    });
    $this->aDraft = inContract($this->a['contract'], fn () => Invoice::query()->where('status', 'draft')->firstOrFail());
    $this->bContract = $this->b['contract'];
    $this->aContract = $this->a['contract'];
    app(ContractContext::class)->clear();
    usePanel('lunar');
});

function invoiceUrl(string $page, array $query): string
{
    return '/admin/'.$page.'?'.http_build_query($query);
}

describe('who may open the invoices (both directions)', function () {
    it('opens the list and a record for a holder of ViewAny:Invoice, and the business details for its permission', function () {
        signedIn(staffWith([InvoicesPage::PERMISSION]));

        $this->get(invoiceUrl('invoices', ['contract' => $this->aContract->slug]))->assertOk()->assertSee('Invoices');
        $this->get(invoiceUrl('invoices/record', ['contract' => $this->aContract->slug, 'invoice' => $this->aSent->id]))->assertOk()->assertSee($this->aSent->number);
        $this->get('/admin/business-details')->assertForbidden();
    });

    it('refuses everyone else: other roles, no authenticator app, no permission, and a client person', function () {
        foreach ([
            staffWith(['Send:Invoice', 'RecordPayment:Invoice', 'Void:Invoice', 'Export:Invoice', 'Update:BusinessDetails', 'ViewAny:OrderDetail']),
            staffMember(mfa: false, roles: [roleWith([InvoicesPage::PERMISSION])->name]),
            staffMember(),
        ] as $refused) {
            $this->flushSession();
            signedIn($refused);
            expect($this->get(invoiceUrl('invoices', ['contract' => $this->aContract->slug]))->status())->not->toBe(200)
                ->and($this->get(invoiceUrl('invoices/record', ['contract' => $this->aContract->slug, 'invoice' => $this->aSent->id]))->status())->not->toBe(200);
        }

        $this->flushSession();
        actAs($this->a['world']['owner']);
        expect($this->get(invoiceUrl('invoices', ['contract' => $this->aContract->slug]))->status())->not->toBe(200);
    });

    it('opens the business details for a super admin and a holder of Update:BusinessDetails only', function () {
        foreach ([superAdmin(), staffWith(['Update:BusinessDetails'])] as $allowed) {
            $this->flushSession();
            signedIn($allowed);
            $this->get('/admin/business-details')->assertOk()->assertSee('Southern Uniforms Pty Ltd');
        }

        foreach ([staffWith(['ViewAny:Invoice', 'Send:Invoice', 'Void:Invoice']), staffMember()] as $refused) {
            $this->flushSession();
            signedIn($refused);
            expect($this->get('/admin/business-details')->status())->not->toBe(200);
        }
    });

    it('changes the business details through the page, and refuses a bad ABN with the reason', function () {
        signedIn(superAdmin());

        Livewire::test(BusinessDetailsPage::class)
            ->callAction('edit', ['legal_name' => 'Southern Uniforms Pty Ltd', 'abn' => '11111111111', 'address' => 'x', 'email' => 'a@example.com'])
            ->assertNotified('Not changed');
        expect(BusinessDetails::query()->first()->abn)->toBe('51824753556');

        Livewire::test(BusinessDetailsPage::class)
            ->callAction('edit', ['legal_name' => 'New Name Pty Ltd', 'abn' => '51 824 753 556', 'address' => 'x', 'email' => 'a@example.com'])
            ->assertNotified('Business details saved');
        expect(BusinessDetails::query()->first()->legal_name)->toBe('New Name Pty Ltd');
    });
});

describe('what staff see, and nothing of another contract', function () {
    it('lists contract A’s invoices for staff limited to A, and 404s contract B', function () {
        signedIn(limitedStaff([InvoicesPage::PERMISSION], [$this->aContract]));

        $draft = Invoice::query()->withoutGlobalScopes()->whereKey($this->aDraft->id)->firstOrFail();
        $sent = Invoice::query()->withoutGlobalScopes()->whereKey($this->aSent->id)->firstOrFail();
        $theirs = Invoice::query()->withoutGlobalScopes()->whereKey($this->bSentId)->firstOrFail();

        Livewire::test(InvoicesPage::class)
            ->assertCanSeeTableRecords([$draft, $sent])->assertCanNotSeeTableRecords([$theirs])
            ->call('setInboxTab', 'draft')->assertCanSeeTableRecords([$draft])->assertCanNotSeeTableRecords([$sent, $theirs])
            ->call('setInboxTab', 'issued')->assertCanSeeTableRecords([$sent])->assertCanNotSeeTableRecords([$draft, $theirs])
            ->call('setInboxTab', 'all')->filterTable('contract', $this->bContract->id)->assertCanNotSeeTableRecords([$theirs]);

        $this->get(invoiceUrl('invoices', ['contract' => $this->bContract->slug]))->assertOk()->assertDontSee($theirs->number);
        $this->get(invoiceUrl('invoices/record', ['contract' => $this->bContract->slug, 'invoice' => $this->bSentId]))->assertNotFound();
        $this->get(invoiceUrl('invoices/record', ['contract' => $this->aContract->slug, 'invoice' => $this->bSentId]))->assertNotFound();
        $this->get(invoiceUrl('invoices/record', ['contract' => $this->aContract->slug, 'invoice' => 999999]))->assertNotFound();
        $this->get('/admin/invoices/record')->assertNotFound();
    });

    it('lists nothing for limited staff with no contracts, and shows overdue ones in the overdue filter', function () {
        signedIn(limitedStaff([InvoicesPage::PERMISSION]));
        Livewire::test(InvoicesPage::class)->assertCountTableRecords(0);

        signedIn(superAdmin());
        $sent = Invoice::query()->withoutGlobalScopes()->whereKey($this->aSent->id)->firstOrFail();
        $this->travelTo(now()->addDays(40));

        Livewire::withQueryParams(['tab' => 'overdue'])->test(InvoicesPage::class)->assertCanSeeTableRecords([$sent]);
    });

    it('lists orders delivered under a version with no billing cycle', function () {
        $none = invoiceWorld(null);
        signedIn(superAdmin());
        app(ContractContext::class)->clear();

        Livewire::withQueryParams(['tab' => 'not_invoiced'])->test(InvoicesPage::class)
            ->assertSee('Orders with no billing cycle set')->assertSee('Order #'.$none['orderId']);
    });

    it('keeps another contract’s invoice out of the page even if the invoice id is swapped after load', function () {
        signedIn(limitedStaff([InvoicesPage::PERMISSION], [$this->aContract]));

        Livewire::withQueryParams(['contract' => $this->aContract->slug, 'invoice' => $this->aSent->id])->test(InvoiceRecord::class)
            ->assertOk()->assertSee($this->aSent->number)
            ->tap(fn ($page) => expect(fn () => $page->set('invoiceId', $this->bSentId))->toThrow(Exception::class, 'locked property'));
    });
});

describe('the record page buttons', function () {
    it('shows each button only to people with its permission and refuses a crafted call from anyone else', function () {
        $params = ['contract' => $this->aContract->slug, 'invoice' => $this->aDraft->id];
        signedIn(staffWith([InvoicesPage::PERMISSION]));

        $page = Livewire::withQueryParams($params)->test(InvoiceRecord::class);
        $page->assertActionHidden('send')->assertActionHidden('discard');

        // A crafted request still cannot send: the service checks the person again.
        $page->call('mountAction', 'send')->call('callMountedAction');
        expect(Invoice::query()->withoutGlobalScopes()->findOrFail($this->aDraft->id)->status)->toBe('draft');

        signedIn(staffWith([InvoicesPage::PERMISSION, 'Send:Invoice']));
        Livewire::withQueryParams($params)->test(InvoiceRecord::class)->assertActionVisible('send')->callAction('send')->assertNotified('Invoice sent');
        expect(Invoice::query()->withoutGlobalScopes()->findOrFail($this->aDraft->id)->status)->toBe('sent');
    });

    it('records a payment and a reversal through the page, and refuses an overpayment with the reason', function () {
        signedIn(staffWith([InvoicesPage::PERMISSION, InvoicePayments::PERMISSION]));
        $page = Livewire::withQueryParams(['contract' => $this->aContract->slug, 'invoice' => $this->aSent->id])->test(InvoiceRecord::class);

        $page->callAction('recordPayment', ['amount' => '12.00', 'paid_on' => now('Australia/Sydney')->toDateString(), 'reference' => 'r'])->assertNotified('Not changed');
        $page->callAction('recordPayment', ['amount' => '5.50', 'paid_on' => now('Australia/Sydney')->toDateString(), 'reference' => 'r'])->assertNotified('Payment recorded');
        expect(InvoicePayment::query()->withoutGlobalScopes()->where('invoice_id', $this->aSent->id)->sum('amount_cents'))->toEqual(550);

        $payment = InvoicePayment::query()->withoutGlobalScopes()->where('invoice_id', $this->aSent->id)->firstOrFail();
        $page->callAction('reversePayment', ['payment' => $payment->id, 'note' => 'Paid by mistake'])->assertNotified('Payment reversed');
        expect(InvoicePayment::query()->withoutGlobalScopes()->where('invoice_id', $this->aSent->id)->count())->toBe(2);
    });

    it('cannot reverse, void or pay against another contract’s invoice or payment, even by crafted id', function () {
        $paymentB = inContract($this->bContract, function () {
            $staff = invoiceStaff([InvoicePayments::PERMISSION]);

            return asStaff($staff, fn () => app(InvoicePayments::class)->record($this->bSentId, 100, now('Australia/Sydney')->toDateString(), null, $staff));
        });
        $keys = ['contract' => $this->aContract->slug, 'invoice' => $this->aSent->id];
        $staff = limitedStaff([InvoicesPage::PERMISSION, InvoicePayments::PERMISSION, 'Void:Invoice', 'Send:Invoice'], [$this->aContract]);
        asStaffIn($this->aContract, $staff, fn () => app(InvoicePayments::class)->record($this->aSent->id, 200, now('Australia/Sydney')->toDateString(), null, $staff));
        app(ContractContext::class)->clear();
        signedIn($staff);
        $before = InvoicePayment::query()->withoutGlobalScopes()->count();

        // The form only offers this invoice's own payments, so contract B's payment id is refused.
        Livewire::withQueryParams($keys)->test(InvoiceRecord::class)->callAction('reversePayment', ['payment' => $paymentB->id, 'note' => 'sneaky'])->assertHasActionErrors(['payment']);

        // The service refuses too: contract B's payment, invoice and void are not found from inside contract A.
        foreach ([
            fn () => app(InvoicePayments::class)->reverse($paymentB->id, 'sneaky', $staff),
            fn () => app(InvoicePayments::class)->record($this->bSentId, 100, now('Australia/Sydney')->toDateString(), null, $staff),
            fn () => app(InvoiceVoids::class)->void($this->bSentId, 'sneaky', false, $staff),
            fn () => app(InvoiceSender::class)->discard($this->bSentId, $staff),
        ] as $attempt) {
            expect(fn () => asStaffIn($this->aContract, $staff, $attempt))->toThrow(ModelNotFoundException::class);
        }

        expect(InvoicePayment::query()->withoutGlobalScopes()->count())->toBe($before)->and(Invoice::query()->withoutGlobalScopes()->findOrFail($this->bSentId)->status)->toBe('sent');
    });

    it('downloads the stored PDF for a holder of Export:Invoice and refuses it for everyone else', function () {
        $params = ['contract' => $this->aContract->slug, 'invoice' => $this->aSent->id];
        signedIn(staffWith([InvoicesPage::PERMISSION]));
        Livewire::withQueryParams($params)->test(InvoiceRecord::class)->assertActionHidden('download');

        signedIn(staffWith([InvoicesPage::PERMISSION, 'Export:Invoice']));
        Livewire::withQueryParams($params)->test(InvoiceRecord::class)->assertActionVisible('download')->callAction('download')->assertFileDownloaded($this->aSent->number.'.pdf');
    });
});

describe('the client page', function () {
    beforeEach(function () {
        usePanel('portal');
    });

    function invoiceViewer(array $world, bool $allowed = true)
    {
        inContract($world['contract'], fn () => $allowed ? grantClientPermissions($world['branchAdminRole'], [P::VIEW_INVOICES]) : null);

        return $world['eastAdmin'];
    }

    it('lists only this contract’s sent invoices and adjustment notes, never drafts, for a role holding invoices.view', function () {
        $me = invoiceViewer($this->a['world']);
        app(ContractContext::class)->set($this->aContract);
        actAs($me);
        $sent = Invoice::query()->findOrFail($this->aSent->id);
        $draft = Invoice::query()->findOrFail($this->aDraft->id);

        Livewire::test(ContractInvoices::class)->assertCanSeeTableRecords([$sent])->assertCanNotSeeTableRecords([$draft])->assertSee($sent->number)
            ->assertDontSee($this->bSent->number);
    });

    it('is refused to a role without invoices.view, to a contract whose ceiling lacks it, and to a guest', function () {
        $me = invoiceViewer($this->a['world'], allowed: false);
        app(ContractContext::class)->set($this->aContract);
        actAs($me);
        expect(ContractInvoices::canAccess())->toBeFalse();

        $owner = $this->a['world']['owner'];
        actAs($owner);
        expect(ContractInvoices::canAccess())->toBeTrue();

        setCeiling($this->aContract, array_values(array_diff(P::all(), [P::VIEW_INVOICES])));
        actAs($owner);
        expect(ContractInvoices::canAccess())->toBeFalse();

        auth('web')->logout();
        expect(ContractInvoices::canAccess())->toBeFalse();
    });

    it('refuses a later request on the page once invoices.view is revoked', function () {
        $me = invoiceViewer($this->a['world']);
        app(ContractContext::class)->set($this->aContract);
        actAs($me);

        $page = Livewire::test(ContractInvoices::class)->assertOk();

        inContract($this->aContract, fn () => $this->a['world']['branchAdminRole']->forceFill(['permissions' => []])->save());
        actAs($me);

        $page->call('$refresh')->assertForbidden();
    });

    it('downloads this contract’s PDF, and finds nothing of another contract by id', function () {
        $me = invoiceViewer($this->a['world']);
        app(ContractContext::class)->set($this->aContract);
        actAs($me);
        $sent = Invoice::query()->findOrFail($this->aSent->id);

        Livewire::test(ContractInvoices::class)->callTableAction('download', $sent)->assertFileDownloaded($sent->number.'.pdf');

        $theirs = Invoice::query()->withoutGlobalScopes()->findOrFail($this->bSentId);
        expect(fn () => Livewire::test(ContractInvoices::class)->callTableAction('download', $theirs))->toThrow(Exception::class);
        $page = Livewire::test(ContractInvoices::class)->assertCanNotSeeTableRecords([$theirs]);
        expect($page->instance())->not->toBeNull();
    });

    it('never serves a draft’s PDF, and refuses a changed file', function () {
        $me = invoiceViewer($this->a['world']);
        app(ContractContext::class)->set($this->aContract);
        actAs($me);
        $draft = Invoice::query()->findOrFail($this->aDraft->id);

        expect(fn () => Livewire::test(ContractInvoices::class)->callTableAction('download', $draft))->toThrow(Exception::class);

        $sent = Invoice::query()->findOrFail($this->aSent->id);
        Storage::disk('local')->put($sent->pdf_path, 'tampered');
        Livewire::test(ContractInvoices::class)->callTableAction('download', $sent)->assertNotified('Not available');
    });
});
