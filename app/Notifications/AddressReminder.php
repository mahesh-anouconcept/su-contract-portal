<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;

/** To an employee who has no delivery address yet. Triggered by task 12C. */
final class AddressReminder extends QueuedPortalNotification
{
    public function __construct(int $contractId, private string $url, bool $isTest = false)
    {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::AddressReminder;
    }

    protected function subject(): string
    {
        return 'Please add your delivery address';
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Add your delivery address',
            ['We need a delivery address before we can send your uniform order to you.'],
            [],
            'Add your address',
            $this->url,
        );
    }
}
