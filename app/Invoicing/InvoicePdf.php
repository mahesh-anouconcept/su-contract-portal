<?php

namespace App\Invoicing;

use App\Lunar\Staff\Cents;
use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

/**
 * Draws an invoice or credit note as a PDF and keeps the file. The page is a fixed template in
 * resources/views/invoices: every value is escaped, and nothing a person typed is read as HTML.
 * dompdf runs locked down: no remote files, no PHP, no JavaScript, and it may read only that
 * template folder (chroot). The PDF is drawn once, at Send (or when a credit note is issued),
 * from the numbers stored on the invoice and our business details as they were then, and its
 * SHA-256 is stored, so a later change never alters what was sent.
 */
final class InvoicePdf
{
    public const DISK = 'local';

    /** Draws the PDF from the invoice's values (the invoice may be unsaved, with its number and seller set). */
    public function render(Invoice $invoice, ?string $citesNumber = null): string
    {
        $seller = (array) $invoice->seller;
        $orders = [];

        foreach ($invoice->lines()->orderBy('order_id')->orderBy('id')->get() as $line) {
            $orders[$line->order_id][] = [
                'description' => $line->description,
                'units' => $line->units,
                'unit' => Cents::format($line->unit_price_cents),
                'total' => Cents::format($line->total_cents),
            ];
        }

        return Pdf::setOptions([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'chroot' => resource_path('views/invoices'),
            'defaultFont' => 'DejaVu Sans',
            'fontDir' => storage_path('fonts'),
            'fontCache' => storage_path('fonts'),
            'tempDir' => sys_get_temp_dir(),
            'allowedProtocols' => [],
        ])->loadView('invoices.pdf', [
            'title' => $invoice->title(),
            'number' => (string) $invoice->number,
            'seller' => $seller,
            'abnFormatted' => trim(chunk_split((string) ($seller['abn'] ?? ''), 3, ' ')),
            'buyer' => $invoice->buyer_name,
            'recipient' => $invoice->recipient_name,
            'issuedOn' => $invoice->issued_on?->format('j F Y'),
            'dueOn' => $invoice->isCreditNote() ? null : $invoice->due_on?->format('j F Y'),
            'citesNumber' => $citesNumber,
            'orders' => $orders,
            'gst' => Cents::format($invoice->gst_cents),
            'total' => Cents::format($invoice->total_cents),
            'isCredit' => $invoice->isCreditNote(),
        ])->output();
    }

    /**
     * Stores the file privately and returns where, and its SHA-256.
     *
     * @return array{path: string, sha256: string}
     */
    public function store(Invoice $invoice, string $bytes): array
    {
        $path = 'invoices/'.$invoice->contract_id.'/'.$invoice->number.'.pdf';
        Storage::disk(self::DISK)->put($path, $bytes);

        return ['path' => $path, 'sha256' => hash('sha256', $bytes)];
    }

    /** The stored PDF of a sent or issued invoice. Refuses if the file is missing or changed. */
    public function read(Invoice $invoice): string
    {
        if ($invoice->pdf_path === null || ! Storage::disk(self::DISK)->exists($invoice->pdf_path)) {
            throw new InvoiceRefused('The PDF for this invoice isn’t available. Ask Southern Uniforms for a copy.');
        }

        $bytes = (string) Storage::disk(self::DISK)->get($invoice->pdf_path);

        if (! hash_equals((string) $invoice->pdf_sha256, hash('sha256', $bytes))) {
            throw new InvoiceRefused('The PDF for this invoice failed its check. Ask Southern Uniforms for a copy.');
        }

        return $bytes;
    }
}
