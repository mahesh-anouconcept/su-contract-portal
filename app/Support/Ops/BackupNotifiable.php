<?php

namespace App\Support\Ops;

use Spatie\Backup\Notifications\Notifiable;

/** Backup alerts go to the super admins, sent at once (not queued). */
final class BackupNotifiable extends Notifiable
{
    /** @return list<string> */
    public function routeNotificationForMail(): array
    {
        return SuperAdminRecipients::emails();
    }
}
