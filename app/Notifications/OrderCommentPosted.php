<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;

/**
 * To each person who may read a new order comment (never for an internal one). The caller has already
 * worked out who that is; the text is the comment itself, shown only to its readers.
 */
final class OrderCommentPosted extends QueuedPortalNotification
{
    public function __construct(
        int $contractId,
        private string $reference,
        private string $author,
        private string $audience,
        private string $excerpt,
        private string $url,
        bool $isTest = false,
    ) {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::OrderComment;
    }

    protected function subject(): string
    {
        return "New comment on order {$this->reference}";
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'There is a new comment on your order',
            ["{$this->author} commented on order {$this->reference}.", $this->excerpt],
            [['Who can read it', $this->audience]],
            'View your orders',
            $this->url,
        );
    }
}
