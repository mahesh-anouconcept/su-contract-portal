<?php

namespace App\Emails;

use App\Audit\SafeUrlResolver;
use App\Models\Audit;
use App\Models\Contract;
use App\Notifications\PortalNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** The sending record: who got which email for which contract. Never the body or the links. */
final class EmailAudit
{
    public static function sent(PortalNotification $notification, mixed $notifiable): void
    {
        if ($notifiable instanceof Model) {
            self::write('email_sent', $notification, $notifiable);
        }
    }

    public static function failed(PortalNotification $notification): void
    {
        if ($notification->contractId !== null) {
            self::write('email_failed', $notification, Contract::query()->findOrFail($notification->contractId));
        }
    }

    private static function write(string $event, PortalNotification $notification, Model $subject): void
    {
        DB::transaction(fn () => Audit::query()->create([
            'contract_id' => $notification->contractId,
            'user_type' => null,
            'user_id' => null,
            'event' => $event,
            'auditable_type' => $subject->getMorphClass(),
            'auditable_id' => $subject->getKey(),
            'old_values' => [],
            'new_values' => ['email' => $notification::type()->value] + ($event !== 'email_failed' || $notification->recipientType === null ? [] : ['recipient_type' => $notification->recipientType, 'recipient_id' => $notification->recipientId]),
            'url' => SafeUrlResolver::current(),
        ]));
    }
}
