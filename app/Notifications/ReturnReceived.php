<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;

/** To the buyer: the returned items arrived. The contract can switch it off. Task 16B. */
final class ReturnReceived extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $reference,
        private string $rma,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::ReturnReceived;
    }

    protected function subject(): string
    {
        return "Return {$this->rma} received";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'We received your return',
            ["The items returned for order {$this->reference} arrived and are being checked. We email you again when the refund or credit is done."],
            [['Return number', $this->rma]],
            'View your returns',
            $this->url,
        );
    }
}
