<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Emails\EmailFormat;
use App\Enums\EmailType;
use Carbon\CarbonInterface;

/** To the card payer. Required. Shows no card detail at all. Triggered by task 14. */
final class CardReceipt extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $reference,
        private int $amountCents,
        private CarbonInterface $paidAt,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::CardReceipt;
    }

    protected function subject(): string
    {
        return "Receipt for order {$this->reference}";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Payment received',
            ["Thank you. We received your card payment for order {$this->reference}."],
            [['Amount paid', EmailFormat::money($this->amountCents)], ['Paid on', EmailFormat::dateTime($this->paidAt)]],
            'View your order',
            $this->url,
        );
    }
}
