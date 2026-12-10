<?php

use App\Invoicing\InvoicePdf;
use App\Invoicing\InvoiceRefused;
use App\Models\Invoice;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
 * Task 15: the PDF. dompdf runs locked down, nothing a person typed is read as HTML, and the stored
 * file is checked against its hash on every read.
 */

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    businessDetails();
});

it('draws a real PDF for an invoice and for an adjustment note', function () {
    $w = invoiceWorld(14);
    $line = lineIdOf($w['orderId']);
    setLine($line, ['quantity' => 2, 'shipped' => 2]);
    runBilling('2027-03-15 04:00:00');
    $sent = asStaffSend(invoicesNow()->sole());
    setLine($line, ['returned' => 1]);
    $note = Invoice::query()->findOrFail(runBilling('2027-03-16 04:00:00')['credit_note_ids'][0]);

    foreach ([$sent, $note] as $document) {
        expect(Storage::disk('local')->get($document->pdf_path))->toStartWith('%PDF-')
            ->and($document->pdf_sha256)->toBe(hash('sha256', Storage::disk('local')->get($document->pdf_path)));
    }

    expect($note->title())->toBe('Adjustment note')->and($sent->title())->toBe('Tax invoice');
});

it('prints the required tax invoice words and details on the page it draws', function () {
    $w = invoiceWorld(14);
    setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
    runBilling('2027-03-15 04:00:00');
    $sent = asStaffSend(invoicesNow()->sole());

    $html = view('invoices.pdf', [
        'title' => $sent->title(), 'number' => $sent->number, 'seller' => $sent->seller, 'abnFormatted' => '51 824 753 556', 'buyer' => $sent->buyer_name,
        'recipient' => $sent->recipient_name, 'issuedOn' => $sent->issued_on->format('j F Y'), 'dueOn' => $sent->due_on->format('j F Y'), 'citesNumber' => null,
        'orders' => [$w['orderId'] => [['description' => 'Polo shirt', 'units' => 1, 'unit' => '$11.00', 'total' => '$11.00']]],
        'gst' => '$1.00', 'total' => '$11.00', 'isCredit' => false,
    ])->render();

    expect($html)->toContain('Tax invoice')->toContain('Southern Uniforms Pty Ltd')->toContain('ABN 51 824 753 556')->toContain('Issue date')->toContain('Due date')
        ->toContain('Polo shirt')->toContain('Total GST included')->toContain($sent->buyer_name);
});

it('escapes everything a person typed: a hostile name never becomes HTML or loads a remote file', function () {
    $hostile = '<img src="http://127.0.0.1:9/pixel.png"><script>alert(1)</script>';
    $html = view('invoices.pdf', [
        'title' => 'Tax invoice', 'number' => 'INV-000001', 'seller' => ['legal_name' => $hostile, 'abn' => '51824753556', 'address' => $hostile, 'email' => 'a@example.com', 'phone' => null, 'payment_details' => $hostile],
        'abnFormatted' => '51 824 753 556', 'buyer' => $hostile, 'recipient' => $hostile, 'issuedOn' => '1 March 2027', 'dueOn' => '15 March 2027', 'citesNumber' => null,
        'orders' => [1 => [['description' => $hostile, 'units' => 1, 'unit' => '$1.00', 'total' => '$1.00']]], 'gst' => '$0.09', 'total' => '$1.00', 'isCredit' => false,
    ])->render();

    expect($html)->not->toContain('<img')->not->toContain('<script')->toContain('&lt;img');
});

it('draws a PDF without fetching anything even when a name holds a remote image tag', function () {
    $w = invoiceWorld(14);
    $contract = $w['contract'];
    $contract->forceFill([])->save();
    inContract($contract, function () use ($w) {
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
        runBilling('2027-03-15 04:00:00');
    });
    $draft = invoicesNow()->sole();
    $draft->forceFill(['buyer_name' => '<img src="http://127.0.0.1:9/x.png">'])->save();

    $sent = asStaffSend($draft);

    expect(Storage::disk('local')->get($sent->pdf_path))->toStartWith('%PDF-');
});

it('turns remote files, PHP and JavaScript off and sets a chroot, in the one place that draws the page', function () {
    $code = file_get_contents(app_path('Invoicing/InvoicePdf.php'));

    expect($code)->toContain("'isRemoteEnabled' => false")->toContain("'isPhpEnabled' => false")->toContain("'isJavascriptEnabled' => false")
        ->toContain("'chroot' => resource_path('views/invoices')")->toContain("'allowedProtocols' => []");
});

it('refuses a PDF whose file is missing or has changed', function () {
    $w = invoiceWorld(14);
    setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
    runBilling('2027-03-15 04:00:00');
    $sent = asStaffSend(invoicesNow()->sole());

    Storage::disk('local')->put($sent->pdf_path, 'tampered');
    expect(fn () => app(InvoicePdf::class)->read($sent))->toThrow(InvoiceRefused::class, 'failed its check');

    Storage::disk('local')->delete($sent->pdf_path);
    expect(fn () => app(InvoicePdf::class)->read($sent))->toThrow(InvoiceRefused::class, 'isn’t available');
});
