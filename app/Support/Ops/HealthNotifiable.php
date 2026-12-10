<?php

namespace App\Support\Ops;

use Spatie\Health\Notifications\Notifiable;

/**
 * Health alerts go to the super admins. The notifications are not queued, so they send at once
 * from the health:check run, even when the queue is the thing that has stopped.
 */
final class HealthNotifiable extends Notifiable
{
    /** @return list<string> */
    public function routeNotificationForMail(): array
    {
        return SuperAdminRecipients::emails();
    }
}
