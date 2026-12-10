<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Emails\EmailFormat;
use App\Enums\EmailType;

/**
 * To the approver. The one email that shows another person's data: the buyer's name and order
 * lines, because the approver must see what they approve (follows task 12B's approver rules).
 * Triggered by task 12B.
 */
final class ApprovalRequest extends QueuedPortalNotification
{
    /** @param  list<array{name: string, quantity: int, total_cents: int}>  $lines */
    public function __construct(
        int $contractId,
        private string $buyerName,
        private string $reference,
        private array $lines,
        private int $totalCents,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::ApprovalRequest;
    }

    protected function subject(): string
    {
        return "Approval needed: order {$this->reference}";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'An order needs your approval',
            ["{$this->buyerName} has asked you to approve order {$this->reference}."],
            [
                ...array_map(fn (array $line): array => ["{$line['quantity']} x {$line['name']}", EmailFormat::money($line['total_cents'])], $this->lines),
                ['Total', EmailFormat::money($this->totalCents)],
            ],
            'Review and decide',
            $this->url,
        );
    }
}
