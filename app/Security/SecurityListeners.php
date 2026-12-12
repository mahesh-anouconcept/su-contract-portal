<?php

namespace App\Security;

use App\Auth\ActingOnBehalf;
use App\Auth\SessionLimits;
use App\Models\User;
use App\Notifications\AccountChanged;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Lunar\Admin\Models\Staff;
use Throwable;

/**
 * Wires the security events that no single screen owns:
 * - a sign-in starts the session clocks (SessionLimits);
 * - a logout writes an audit row (a failure to audit never keeps a person signed in);
 * - a change to a person's password, email address or app code emails that person (ASVS 2.2.3, 2.5).
 */
final class SecurityListeners
{
    public static function register(): void
    {
        Event::listen(Login::class, static fn (Login $login) => SessionLimits::start());

        Event::listen(Logout::class, static function (Logout $logout): void {
            if ($logout->guard === 'staff' && ActingOnBehalf::inSession()) {
                app(ActingOnBehalf::class)->endForStaffSignOut();
            }

            try {
                SecurityEvents::record('logout', $logout->guard, null, $logout->user);
            } catch (Throwable $failed) {
                report($failed);
            }
        });

        User::updated(static fn (User $person) => self::tellPerson($person));
        Staff::updated(static fn (Staff $person) => self::tellPerson($person));
    }

    private static function tellPerson(Model $person): void
    {
        // The first password set by an invitation is the person's own doing, not a change.
        $activating = $person->wasChanged('activated_at') && $person->getOriginal('activated_at') === null;

        $changes = array_values(array_filter([
            $person->wasChanged('password') && ! $activating ? 'password' : null,
            $person->wasChanged('email') ? 'email address' : null,
            // Replacing or removing the app is a change. The first enrolment is the person's own set-up, not one.
            $person->wasChanged('app_authentication_secret') && filled($person->getRawOriginal('app_authentication_secret')) ? 'authenticator app' : null,
        ]));

        if ($changes === []) {
            return;
        }

        // An email change goes to the address that held the account before the change.
        $address = (string) ($person->wasChanged('email') ? $person->getOriginal('email') : $person->getAttribute('email'));

        // Removed people and recipients carry a system placeholder address: nobody to tell.
        if ($address === '' || self::isPlaceholder($address) || self::isPlaceholder((string) $person->getAttribute('email'))) {
            return;
        }

        Notification::route('mail', $address)->notify(new AccountChanged($changes));
    }

    private static function isPlaceholder(string $address): bool
    {
        $address = Str::lower($address);

        return Str::endsWith($address, '@removed.invalid') || Str::endsWith($address, '@recipients.invalid');
    }
}
