<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Emails\EmailFormat;
use App\Enums\EmailType;
use Carbon\CarbonInterface;

/** To the contract's billing contact. Required. Triggered by task 15. */
final class InvoiceSent extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $invoiceNumber,
        private int $totalCents,
        private CarbonInterface $dueOn,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::InvoiceSent;
    }

    protected function subject(): string
    {
        return "Invoice {$this->invoiceNumber}";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Your invoice is ready',
            ["Invoice {$this->invoiceNumber} is ready to view."],
            [['Amount due', EmailFormat::money($this->totalCents)], ['Due on', EmailFormat::date($this->dueOn)]],
            'View the invoice',
            $this->url,
        );
    }
}
