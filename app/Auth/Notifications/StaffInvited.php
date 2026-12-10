<?php

namespace App\Auth\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

/** The invitation email. Sent immediately (not queued), so the link is never stored in a job. */
final class StaffInvited extends Notification
{
    public function __construct(#[SensitiveParameter] public readonly string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your Southern Uniforms staff account')
            ->line('You have been invited to the Southern Uniforms staff panel.')
            ->action('Set your password', $this->url)
            ->line('This link works once and expires in 72 hours. After setting your password you will set up an authenticator app.');
    }
}
