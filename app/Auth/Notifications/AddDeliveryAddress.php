<?php

namespace App\Auth\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** The weekly-at-most reminder that a person has no delivery address yet (task 12D). */
final class AddDeliveryAddress extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $contractName, public readonly string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Please add your delivery address')
            ->line('Please add your delivery address so your '.$this->contractName.' uniform orders can be sent to you.')
            ->action('Add your address', $this->url);
    }
}
