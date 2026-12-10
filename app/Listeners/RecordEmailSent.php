<?php

namespace App\Listeners;

use App\Emails\EmailAudit;
use App\Notifications\PortalNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Adds each sent portal email to the audit log: who, which email, which contract. No body.
 * The email has already gone, so a failed audit write must not fail the job: a retry would send it twice.
 */
final class RecordEmailSent
{
    public function handle(NotificationSent $event): void
    {
        if (! $event->notification instanceof PortalNotification || $event->channel !== 'mail') {
            return;
        }

        try {
            EmailAudit::sent($event->notification, $event->notifiable);
        } catch (Throwable $exception) {
            Log::critical('A sent email could not be audited.', [
                'email' => $event->notification::type()->value,
                'exception' => $exception::class,
            ]);
        }
    }
}
