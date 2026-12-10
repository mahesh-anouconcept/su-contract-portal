<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;

/** To the buyer or the recipient contact: the parcel and its tracking number. Triggered by task 16. */
final class OrderShipped extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $reference,
        private string $carrier,
        private string $trackingNumber,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::Shipped;
    }

    protected function subject(): string
    {
        return "Order {$this->reference} has shipped";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Your order is on its way',
            ["Order {$this->reference} has shipped."],
            [['Carrier', $this->carrier], ['Tracking number', $this->trackingNumber]],
            'View your order',
            $this->url,
        );
    }
}
