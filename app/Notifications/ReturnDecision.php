<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;

/** To the buyer: their return was approved or rejected. The contract can switch it off. Task 16B. */
final class ReturnDecision extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $reference,
        private string $rma,
        private bool $approved,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::ReturnDecision;
    }

    protected function subject(): string
    {
        return "Return {$this->rma} ".($this->approved ? 'approved' : 'not approved');
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            $this->approved ? 'Your return was approved' : 'Your return was not approved',
            [$this->approved
                ? "The return for order {$this->reference} was approved. Send the items back with the returns slip from your Returns page. Your refund or credit follows once we receive them."
                : "The return for order {$this->reference} was not approved. Nothing has changed on your order. Open your returns for the reason."],
            [['Return number', $this->rma]],
            'View your returns',
            $this->url,
        );
    }
}
