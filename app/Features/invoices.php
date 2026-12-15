<?php

use App\Filament\Client\Pages\ContractInvoices;
use App\Filament\Staff\Pages\BusinessDetailsPage;
use App\Filament\Staff\Pages\InvoiceRecord;
use App\Filament\Staff\Pages\InvoicesPage;

/** Task 15: employer invoices, credit notes (adjustment notes), payments, and our business details. */
return [
    'staff' => [
        'pages' => [
            // Each page checks its own permission (canAccess) and asks again on every Livewire request.
            InvoicesPage::class => ['routes' => ['pages.invoices'], 'shield_exclude' => true],
            InvoiceRecord::class => ['routes' => ['pages.invoice-record', 'pages.old.invoices-record'], 'shield_exclude' => true],
            // Super admin, or a holder of Update:BusinessDetails.
            BusinessDetailsPage::class => ['routes' => ['pages.business-details'], 'shield_exclude' => true],
        ],
    ],
    'client' => [
        'pages' => [
            ContractInvoices::class => ['routes' => ['pages.invoices']],
        ],
    ],
    'permissions' => [
        'Invoices' => [
            'sort' => 46,
            'description' => 'Employer invoices: review and send drafts, record payments, void, download PDFs, and our business details.',
            'labels' => [
                'ViewAny:Invoice' => 'See invoices, drafts and overdue invoices in the contracts you may see',
                'Send:Invoice' => 'Send or discard a draft invoice',
                'RecordPayment:Invoice' => 'Record, or reverse, a payment on an invoice',
                'Void:Invoice' => 'Void a sent invoice (issues an adjustment note)',
                'Export:Invoice' => 'Download invoice and adjustment note PDFs',
                'Update:BusinessDetails' => 'Change Southern Uniforms’ business details printed on invoices',
            ],
        ],
    ],
    'action_only' => ['ViewAny:Invoice', 'Send:Invoice', 'RecordPayment:Invoice', 'Void:Invoice', 'Export:Invoice', 'Update:BusinessDetails'],
];
