<?php

namespace App\Auth\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use SensitiveParameter;

final class ClientInvited extends Notification
{
    public function __construct(#[SensitiveParameter] public readonly string $url, public readonly string $contractName) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your uniform ordering account')
            ->line('You have been invited to order uniforms for '.$this->contractName.' through Southern Uniforms.')
            ->action('Set your password', $this->url)
            ->line('This link works once and expires in 72 hours. After setting your password you will set up an authenticator app.');
    }
}
