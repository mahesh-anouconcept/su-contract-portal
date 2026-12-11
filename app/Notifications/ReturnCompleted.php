<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Emails\EmailFormat;
use App\Enums\EmailType;

/** To the buyer: the return is finished, with what was refunded to the card and how many items count. Required. Task 16B. */
final class ReturnCompleted extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $reference,
        private string $rma,
        private int $refundCents,
        private int $acceptedUnits,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::ReturnCompleted;
    }

    protected function subject(): string
    {
        return "Return {$this->rma} finished";
    }

    protected function content(): EmailContent
    {
        $rows = [['Return number', $this->rma], ['Items accepted', (string) $this->acceptedUnits]];

        if ($this->refundCents > 0) {
            $rows[] = ['Refund to your card', EmailFormat::money($this->refundCents)];
        }

        return new EmailContent(
            'Your return is finished',
            ["The return for order {$this->reference} is finished."
                .($this->refundCents > 0 ? ' The refund is on its way to your original payment method.' : '')
                .' Any item that was not accepted is not refunded or credited.'],
            $rows,
            'View your returns',
            $this->url,
        );
    }
}
