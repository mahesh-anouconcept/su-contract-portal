<?php

namespace App\Orders;

use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Draws a packing slip as a PDF from PackingSlipData. Same locked-down dompdf settings as the invoice
 * PDF: no remote files, no PHP, no JavaScript, and only the slip's own template folder may be read.
 * Every value is escaped by the template.
 */
final class PackingSlipPdf
{
    /** @param  array<string, mixed>  $slip */
    public function render(array $slip): string
    {
        return Pdf::setOptions([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'chroot' => resource_path('views/orders'),
            'defaultFont' => 'DejaVu Sans',
            'fontDir' => storage_path('fonts'),
            'fontCache' => storage_path('fonts'),
            'tempDir' => sys_get_temp_dir(),
            'allowedProtocols' => [],
        ])->loadView('orders.packing-slip-pdf', ['slip' => $slip])->setPaper('a4')->output();
    }
}
