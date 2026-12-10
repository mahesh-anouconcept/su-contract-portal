<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Emails\EmailFormat;
use App\Enums\EmailType;

/** To the buyer: their own order lines and their own delivery address. Triggered by task 13A. */
final class OrderConfirmation extends QueuedPortalNotification
{
    /** @param  list<array{name: string, quantity: int, total_cents: int}>  $lines */
    public function __construct(
        int $contractId,
        private string $reference,
        private array $lines,
        private int $totalCents,
        private string $deliveryAddress,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::OrderConfirmation;
    }

    protected function subject(): string
    {
        return "Order {$this->reference} received";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Thank you for your order',
            ["We have received order {$this->reference}.", "Delivering to: {$this->deliveryAddress}"],
            [
                ...array_map(fn (array $line): array => ["{$line['quantity']} x {$line['name']}", EmailFormat::money($line['total_cents'])], $this->lines),
                ['Total', EmailFormat::money($this->totalCents)],
            ],
            'View your order',
            $this->url,
        );
    }
}
