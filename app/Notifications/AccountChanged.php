<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;

/**
 * Tells a person that their password, email address or two-step sign-in changed (ASVS 2.2.3, 2.5).
 * No contract, no link, and it never says what the new value is.
 */
final class AccountChanged extends QueuedPortalNotification
{
    /** @param  list<string>  $changes  what changed, in plain words */
    public function __construct(private array $changes, bool $isTest = false)
    {
        parent::__construct(null, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::AccountChanged;
    }

    protected function subject(): string
    {
        return 'Your sign-in details changed';
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Your sign-in details changed',
            [
                'These details of your Southern Uniforms portal account changed: '.implode(', ', $this->changes).'.',
                'If you made this change, you need do nothing.',
                'If you did not, contact Southern Uniforms at once and reset your password.',
            ],
        );
    }
}
