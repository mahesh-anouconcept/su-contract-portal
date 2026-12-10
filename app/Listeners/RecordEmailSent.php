<?php

namespace App\Listeners;

use App\Emails\EmailAudit;
use App\Notifications\PortalNotification;
use Illuminate\Notifications\Events\NotificationSent;

/** Adds each sent portal email to the audit log: who, which email, which contract. No body. */
final class RecordEmailSent
{
    public function handle(NotificationSent $event): void
    {
        if ($event->notification instanceof PortalNotification && $event->channel === 'mail') {
            EmailAudit::sent($event->notification, $event->notifiable);
        }
    }
}
