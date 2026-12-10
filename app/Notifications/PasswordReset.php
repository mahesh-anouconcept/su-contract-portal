<?php

namespace App\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use SensitiveParameter;

/**
 * Password reset for staff and client people. No contract. Queued encrypted, so the live link
 * never sits readable in the jobs table or a backup (failed_jobs is pruned weekly).
 */
final class PasswordReset extends QueuedPortalNotification implements ShouldBeEncrypted
{
    public function __construct(#[SensitiveParameter] private string $url, bool $isTest = false)
    {
        parent::__construct(null, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::PasswordReset;
    }

    protected function subject(): string
    {
        return 'Reset your password';
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Reset your password',
            ['We received a request to reset your password. If you did not ask for this, ignore this email and nothing changes.'],
            [],
            'Choose a new password',
            $this->url,
            'This link works once and expires soon.',
        );
    }
}
