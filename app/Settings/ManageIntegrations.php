<?php

namespace App\Settings;

use App\Auth\PanelAccess;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\Models\IntegrationSetting;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use Lunar\Admin\Models\Staff;
use SensitiveParameter;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * The one writer of integration settings. A super admin (active, with app MFA), with a
 * fresh one-time code (StepUp, one action per group and change), saves or clears a group.
 * Every check runs here, so a screen cannot skip one. A field left empty keeps its stored value.
 */
final class ManageIntegrations
{
    /** @var array<string, list<string>> group => its setting keys */
    public const GROUPS = [
        'stripe' => ['stripe.mode', 'stripe.publishable_key', 'stripe.secret_key', 'stripe.webhook_secret'],
        'shipstation' => ['shipstation.api_key', 'shipstation.api_secret', 'shipstation.store_id', 'shipstation.webhook_token'],
    ];

    private const FORMATS = [
        'stripe.publishable_key' => '/^pk_(test|live)_[A-Za-z0-9]{8,200}$/',
        'stripe.secret_key' => '/^(sk|rk)_(test|live)_[A-Za-z0-9]{8,200}$/',
        'stripe.webhook_secret' => '/^whsec_[A-Za-z0-9]{8,200}$/',
        'shipstation.api_key' => '/^[A-Za-z0-9_\-]{8,100}$/',
        'shipstation.api_secret' => '/^[A-Za-z0-9_\-]{8,100}$/',
        'shipstation.store_id' => '/^[0-9]{1,12}$/',
        'shipstation.webhook_token' => '/^[A-Za-z0-9]{40,64}$/',
    ];

    public function __construct(private readonly StepUp $stepUp, private readonly Integrations $integrations) {}

    public static function stepUpAction(string $verb, string $group): string
    {
        return "{$verb}-integrations:{$group}";
    }

    /**
     * Saves the given keys of a group (key => new value; empty means keep what is stored).
     *
     * @param  array<string, mixed>  $input
     */
    public function save(string $group, #[SensitiveParameter] array $input, #[SensitiveParameter] ?string $code, Staff $by): void
    {
        $this->actor($by);
        $changes = $this->validated($group, $input);

        $this->assertFreshCode(self::stepUpAction('save', $group), $code);

        DB::transaction(function () use ($changes): void {
            foreach ($changes as $key => $value) {
                $this->put($key, $value);
            }
        });

        $this->applied();
    }

    /** Removes every saved value of a group, so the server's `.env` values (if any) apply again. */
    public function clear(string $group, #[SensitiveParameter] ?string $code, Staff $by): void
    {
        $this->actor($by);
        $keys = self::GROUPS[$group] ?? throw new AuthorizationException('Unknown integration.');

        $this->assertFreshCode(self::stepUpAction('clear', $group), $code);

        DB::transaction(function () use ($keys): void {
            foreach (IntegrationSetting::query()->whereIn('key', $keys)->get() as $row) {
                $row->delete();
            }
        });

        $this->applied();
    }

    /**
     * Makes a new random ShipStation webhook token (the old address stops working at once), saves it
     * as a secret and returns it. It is shown once: the super admin puts it in the webhook address
     * registered in ShipStation. Needs a fresh one-time code.
     */
    public function regenerateShipStationToken(#[SensitiveParameter] ?string $code, Staff $by): string
    {
        $this->actor($by);
        $this->assertFreshCode(self::stepUpAction('save', 'shipstation'), $code);
        $token = Str::random(48);

        DB::transaction(fn () => $this->put('shipstation.webhook_token', $token));
        $this->applied();

        return $token;
    }

    /** Asks Stripe for the account balance (read only) with the key in use. Returns the account's mode as Stripe reports it. */
    public function testStripe(Staff $by): string
    {
        $this->actor($by);

        if (! $this->integrations->has('stripe.secret_key')) {
            throw ValidationException::withMessages(['stripe' => 'There is no Stripe secret key yet.']);
        }

        try {
            $balance = app(StripeClient::class)->balance->retrieve();
        } catch (LogicException $refused) {
            // No usable key, or a live key outside production (the client refuses it). The message names no key.
            throw ValidationException::withMessages(['stripe' => $refused->getMessage()]);
        } catch (ApiErrorException $failure) {
            // Stripe's text can echo part of the key, so only the status is shown.
            throw ValidationException::withMessages(['stripe' => 'Stripe refused the connection (status '.($failure->getHttpStatus() ?? 'none').'). Check the secret key.']);
        }

        return $balance->livemode ? 'live' : 'test';
    }

    /**
     * The checked new values, key => value. Throws a ValidationException with a plain reason.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    private function validated(string $group, #[SensitiveParameter] array $input): array
    {
        $keys = self::GROUPS[$group] ?? throw new AuthorizationException('Unknown integration.');
        $changes = [];

        foreach ($keys as $key) {
            $field = $this->field($key);
            $value = $input[$field] ?? null;

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $value = trim($value);

            if ($key === 'stripe.mode') {
                if (! in_array($value, ['test', 'live'], true)) {
                    throw ValidationException::withMessages([$field => 'Choose test or live.']);
                }
            } elseif (preg_match(self::FORMATS[$key], $value) !== 1) {
                throw ValidationException::withMessages([$field => $this->formatHint($key)]);
            }

            $changes[$key] = $value;
        }

        if ($group === 'stripe') {
            $this->assertStripeModes($changes);
        }

        return $changes;
    }

    /**
     * The mode and every Stripe key that would be in use after this save must agree, and live
     * mode is for production only (live Stripe is read-only elsewhere).
     *
     * @param  array<string, string>  $changes
     */
    private function assertStripeModes(array $changes): void
    {
        $mode = $changes['stripe.mode'] ?? $this->integrations->stripeMode();

        if ($mode === 'live' && ! app()->environment('production')) {
            throw ValidationException::withMessages(['mode' => 'Live Stripe keys are only allowed on the production site.']);
        }

        foreach (['stripe.publishable_key', 'stripe.secret_key'] as $key) {
            $value = $changes[$key] ?? $this->integrations->get($key);

            if ($value === null) {
                continue;
            }

            $keyMode = str_contains($value, '_live_') ? 'live' : 'test';

            if ($keyMode !== $mode) {
                $field = $this->field($key);
                $message = isset($changes[$key])
                    ? "This is a {$keyMode} key but the mode is {$mode}."
                    : "The key already in use is a {$keyMode} key but the mode is {$mode}. Replace it too.";

                throw ValidationException::withMessages([$field => $message]);
            }
        }
    }

    private function formatHint(string $key): string
    {
        return match ($key) {
            'stripe.publishable_key' => 'A publishable key starts with pk_test_ or pk_live_.',
            'stripe.secret_key' => 'A secret key starts with sk_test_, sk_live_, rk_test_ or rk_live_.',
            'stripe.webhook_secret' => 'A webhook signing secret starts with whsec_.',
            'shipstation.store_id' => 'A store id is a number, for example 123456.',
            'shipstation.webhook_token' => 'A webhook token is made by the system.',
            default => 'Use only letters, numbers, dashes and underscores (8 to 100 characters).',
        };
    }

    /** The form field name for a key: the part after the dot, with mode as "mode". */
    private function field(string $key): string
    {
        $name = explode('.', $key, 2)[1];

        return $name;
    }

    private function put(string $key, #[SensitiveParameter] string $value): void
    {
        $row = IntegrationSetting::query()->where('key', $key)->lockForDelete()->first();

        if ($row !== null && Integrations::KEYS[$key]['secret'] && ! $this->readable($row)) {
            // Saved under an earlier app key: it cannot be read, so it is removed (audited) and replaced.
            $row->delete();
            $row = null;
        }

        $row ??= (new IntegrationSetting)->forceFill(['key' => $key]);

        if (Integrations::KEYS[$key]['secret']) {
            $row->forceFill(['secret' => $value, 'secret_set' => true, 'secret_version' => $row->secret_version + 1]);
        } elseif ($row->value === $value) {
            return;
        } else {
            $row->forceFill(['value' => $value]);
        }

        $row->save();
    }

    private function readable(IntegrationSetting $row): bool
    {
        $raw = $row->getRawOriginal('secret');

        try {
            if (! is_string($raw) || $raw === '') {
                return true;
            }

            Crypt::decryptString($raw);

            return true;
        } catch (DecryptException) {
            return false;
        }
    }

    /** A saved change applies to this request and to the next ones: forget what was read, and the Stripe client built from it. */
    private function applied(): void
    {
        $this->integrations->flush();
        app()->forgetInstance(StripeClient::class);
    }

    private function assertFreshCode(string $action, #[SensitiveParameter] ?string $code): void
    {
        $accepted = filled($code)
            && $this->stepUp->confirm(StaffRoles::GUARD, $action, 0, (string) $code)
            && $this->stepUp->consume(StaffRoles::GUARD, $action, 0);

        if (! $accepted) {
            throw ValidationException::withMessages(['code' => 'Enter the current 6-digit code from your authenticator app. Each code works only once.']);
        }
    }

    /** The signed-in super admin, read again from the database. */
    private function actor(Staff $by): Staff
    {
        $fresh = $by->is(Auth::guard(StaffRoles::GUARD)->user()) ? Staff::query()->find($by->getKey()) : null;

        if ($fresh === null || ! PanelAccess::isActiveSuperAdmin($fresh)) {
            throw new AuthorizationException('Only a super admin can change integration settings.');
        }

        return $fresh;
    }
}
