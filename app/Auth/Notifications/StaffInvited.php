<?php

namespace App\Auth\Notifications;

use App\Emails\EmailContent;
use App\Emails\EmailLink;
use App\Enums\EmailType;
use App\Notifications\QueuedPortalNotification;
use SensitiveParameter;

/** The staff invitation. No contract. Queued encrypted, so the link is never readable in a job. */
final class StaffInvited extends QueuedPortalNotification
{
    /** Sent inside the invitation's own transaction, so a send that fails rolls the invitation back (StaffInvitationTest pins this). */
    protected const AFTER_COMMIT = false;

    public function __construct(#[SensitiveParameter] public string $url, bool $isTest = false)
    {
        EmailLink::assertSigned($url);
        parent::__construct(null, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::StaffInvitation;
    }

    protected function subject(): string
    {
        return 'Your Southern Uniforms staff account';
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Your staff account',
            ['You have been invited to the Southern Uniforms staff panel.'],
            [],
            'Set your password',
            $this->url,
            'This link works once and expires in 72 hours. After setting your password you will set up an authenticator app.',
        );
    }
}
