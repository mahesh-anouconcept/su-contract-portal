<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;
use Illuminate\Support\Facades\Notification;
use RuntimeException;

/**
 * Health, backup and failed-job alerts to the super admin. Sent at once, never queued, so a
 * stuck queue cannot block its own alarm. No contract, no customer data.
 */
final class SystemAlert extends PortalNotification
{
    /** @param  list<string>  $lines */
    public function __construct(private string $alertSubject, private array $lines, bool $isTest = false)
    {
        parent::__construct(null, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::SystemAlert;
    }

    /** @param  list<string>  $lines */
    public static function send(string $subject, array $lines): void
    {
        $to = config('emails.alert_to');

        if (! is_string($to) || $to === '') {
            throw new RuntimeException('EMAIL_ALERT_TO is not set: the alert could not be sent.');
        }

        Notification::route('mail', $to)->notifyNow(new self($subject, $lines));
    }

    protected function subject(): string
    {
        return 'Alert: '.$this->alertSubject;
    }

    protected function content(): EmailContent
    {
        return new EmailContent($this->alertSubject, $this->lines);
    }
}
