<?php

namespace App\Settings;

use App\Models\IntegrationSetting;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Reads integration credentials: the value the super admin saved in the staff panel, else the
 * server's `.env` value (through config/services.php). One instance per request or job (Scoped),
 * so a changed key applies from the next request. Only stored rows are remembered, never config.
 */
#[Scoped]
final class Integrations
{
    /**
     * key => whether it is a secret, and the config entry that holds the `.env` fallback.
     *
     * @var array<string, array{secret: bool, config: string|null, label: string}>
     */
    public const KEYS = [
        'stripe.publishable_key' => ['secret' => false, 'config' => 'services.stripe.key', 'label' => 'Publishable key'],
        'stripe.secret_key' => ['secret' => true, 'config' => 'services.stripe.secret', 'label' => 'Secret key'],
        'stripe.webhook_secret' => ['secret' => true, 'config' => 'services.stripe.webhook_secret', 'label' => 'Webhook signing secret'],
        'stripe.mode' => ['secret' => false, 'config' => null, 'label' => 'Mode'],
        'shipstation.api_key' => ['secret' => true, 'config' => 'services.shipstation.key', 'label' => 'API key'],
        'shipstation.api_secret' => ['secret' => true, 'config' => 'services.shipstation.secret', 'label' => 'API secret'],
        'shipstation.store_id' => ['secret' => false, 'config' => null, 'label' => 'Store id'],
        'shipstation.webhook_token' => ['secret' => true, 'config' => null, 'label' => 'Webhook token'],
    ];

    /** @var array<string, string>|null key => stored value (decrypted) */
    private ?array $stored = null;

    /** The effective value, or null when neither a saved value nor an `.env` value exists. */
    public function get(string $key): ?string
    {
        $stored = $this->stored()[$key] ?? null;

        if ($stored !== null) {
            return $stored;
        }

        $config = self::KEYS[$key]['config'] ?? null;
        $fallback = $config === null ? null : config($config);

        return is_string($fallback) && $fallback !== '' ? $fallback : null;
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    /** Where the effective value comes from: `saved` (staff panel), `server` (.env) or `none`. */
    public function source(string $key): string
    {
        return match (true) {
            isset($this->stored()[$key]) => 'saved',
            $this->has($key) => 'server',
            default => 'none',
        };
    }

    /** The last four characters of a secret, for the "set, ends …1234" hint. The value itself never leaves the server. */
    public function endsWith(string $key): ?string
    {
        $value = $this->get($key);

        return $value === null ? null : substr($value, -4);
    }

    /** `test` or `live`: always `test` outside production; there, the saved mode, else the mode of the effective secret key, else `test`. */
    public function stripeMode(): string
    {
        if (! app()->environment('production')) {
            return 'test';
        }

        $mode = $this->get('stripe.mode');

        if (in_array($mode, ['test', 'live'], true)) {
            return $mode;
        }

        return str_contains((string) $this->get('stripe.secret_key'), '_live_') ? 'live' : 'test';
    }

    /** Forget what was read, after a save. */
    public function flush(): void
    {
        $this->stored = null;
    }

    /** @return array<string, string> */
    private function stored(): array
    {
        if ($this->stored !== null) {
            return $this->stored;
        }

        $stored = [];

        foreach (IntegrationSetting::query()->get() as $row) {
            try {
                $value = (self::KEYS[$row->key]['secret'] ?? false) ? $this->decrypt($row->getRawOriginal('secret')) : $row->value;
            } catch (DecryptException) {
                // The app key changed since the secret was saved: treat it as not set.
                Log::warning("Integration setting {$row->key} cannot be decrypted; using the server value.");

                continue;
            }

            if (is_string($value) && $value !== '') {
                $stored[$row->key] = $value;
            }
        }

        return $this->stored = $stored;
    }

    /** The encrypted cast stores Crypt::encryptString(); this reads it back and lets a bad value throw. */
    private function decrypt(mixed $raw): ?string
    {
        return is_string($raw) && $raw !== '' ? Crypt::decryptString($raw) : null;
    }
}
