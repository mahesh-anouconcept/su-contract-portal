<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;

/**
 * A security alert to the super admins (see SecurityAlerts). Queued and encrypted like every portal
 * email. No contract, and the lines never hold secrets.
 */
final class SecurityAlert extends QueuedPortalNotification
{
    /** @param  list<string>  $lines */
    public function __construct(private string $alertSubject, private array $lines, bool $isTest = false)
    {
        parent::__construct(null, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::SecurityAlert;
    }

    protected function subject(): string
    {
        return 'Security alert: '.$this->alertSubject;
    }

    protected function content(): EmailContent
    {
        return new EmailContent($this->alertSubject, $this->lines);
    }
}
