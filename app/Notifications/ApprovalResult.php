<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;

/** To the buyer: their order was approved or rejected. Triggered by task 12B. */
final class ApprovalResult extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $reference,
        private bool $approved,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::ApprovalResult;
    }

    protected function subject(): string
    {
        return "Order {$this->reference} ".($this->approved ? 'approved' : 'rejected');
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            $this->approved ? 'Your order was approved' : 'Your order was not approved',
            [$this->approved
                ? "Order {$this->reference} was approved and is being processed."
                : "Order {$this->reference} was rejected. Nothing has been charged."],
            [],
            'View your order',
            $this->url,
        );
    }
}
