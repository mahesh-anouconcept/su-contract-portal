<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Emails\EmailFormat;
use App\Enums\EmailType;

/** To the card payer. Required. Triggered by task 14. */
final class Refund extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $reference,
        private int $amountCents,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::Refund;
    }

    protected function subject(): string
    {
        return "Refund for order {$this->reference}";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Your refund is on its way',
            ["We refunded part or all of order {$this->reference} to your original payment method. Your bank may take a few days to show it."],
            [['Refund amount', EmailFormat::money($this->amountCents)]],
            'View your order',
            $this->url,
        );
    }
}
