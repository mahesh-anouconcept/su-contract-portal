<?php

namespace App\Auth\Notifications;

use App\Emails\EmailContent;
use App\Enums\EmailType;
use App\Notifications\QueuedPortalNotification;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use SensitiveParameter;

/** The client invitation (task 4B). Queued encrypted, so the link is never readable in a job. */
final class ClientInvited extends QueuedPortalNotification implements ShouldBeEncrypted
{
    public function __construct(int $contractId, #[SensitiveParameter] public string $url, public string $contractName, bool $isTest = false)
    {
        parent::__construct($contractId, $isTest);
    }

    public static function type(): EmailType
    {
        return EmailType::Invitation;
    }

    protected function subject(): string
    {
        return 'Your uniform ordering account';
    }

    protected function content(): EmailContent
    {
        return new EmailContent(
            'Your uniform ordering account',
            ["You have been invited to order uniforms for {$this->contractName} through Southern Uniforms."],
            [],
            'Set your password',
            $this->url,
            'This link works once and expires in 72 hours. After setting your password you will set up an authenticator app.',
        );
    }
}
