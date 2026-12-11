<?php

namespace App\Security;

use App\Audit\SafeUrlResolver;
use App\Models\Audit;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Request;
use Illuminate\Support\Str;

/**
 * Audit rows for security events that belong to no record (ASVS 7.2.1, 7.2.2): failed sign-ins,
 * lockouts, wrong one-time codes and logouts. A row holds the event, the guard, the address and
 * browser, and a keyed hash of the email (never the email, never a password or code). The person is
 * the actor when known. The rows carry no contract, so only the super admin sees them.
 */
final class SecurityEvents
{
    public const SUBJECT_TYPE = 'security_event';

    public static function record(string $event, string $guard, ?string $email = null, ?Authenticatable $actor = null): void
    {
        $new = ['guard' => $guard];

        if ($email !== null && trim($email) !== '') {
            $new['email_hash'] = self::emailHash($email);
        }

        DB::transaction(fn () => Audit::query()->create([
            'contract_id' => null,
            'user_type' => $actor instanceof Model ? $actor->getMorphClass() : null,
            'user_id' => $actor?->getAuthIdentifier(),
            'event' => $event,
            'auditable_type' => self::SUBJECT_TYPE,
            'auditable_id' => 0,
            'old_values' => [],
            'new_values' => $new,
            'url' => SafeUrlResolver::current(),
            'ip_address' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]));
    }

    /** A keyed hash, so a leaked audit table cannot be matched against a list of known emails. */
    public static function emailHash(string $email): string
    {
        return hash_hmac('sha256', Str::lower(trim($email)), (string) config('app.key'));
    }
}
