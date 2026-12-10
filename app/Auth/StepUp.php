<?php

namespace App\Auth;

use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;
use SensitiveParameter;

/**
 * A fresh one-time code from the authenticator app before a serious action (restore, contract
 * deletion, archive restore, granting restore). Each serious action:
 *   1. asks for a code and calls confirm() for its action and target;
 *   2. calls consume() for the same action and target, then re-checks its own policy.
 *
 * - The code is checked against the signed-in principal's own secret, and can never be used
 *   twice (Filament's replay protection). Recovery codes never work here.
 * - A grant is bound to the session, guard, principal, action and target, and lasts 5 minutes.
 * - consume() succeeds once per grant, under a cache lock, so concurrent requests cannot share it.
 * - At most 5 attempts a minute per principal.
 */
final class StepUp
{
    public const GRANT_SECONDS = 300;

    public const MAX_ATTEMPTS_PER_MINUTE = 5;

    public function confirm(string $guard, string $action, string|int|null $target, #[SensitiveParameter] string $code): bool
    {
        $principal = Auth::guard($guard)->user();

        if (! $principal instanceof HasAppAuthentication) {
            return false;
        }

        $this->throttle($guard, $principal);

        $secret = $principal->getAppAuthenticationSecret();

        if (blank($secret) || ! $this->appAuthentication()->verifyCode($code, $secret, shouldPreventCodeReuse: true)) {
            return false;
        }

        Cache::put($this->grantKey($guard, $principal, $action, $target), true, self::GRANT_SECONDS);

        return true;
    }

    public function consume(string $guard, string $action, string|int|null $target): bool
    {
        $principal = Auth::guard($guard)->user();

        if ($principal === null) {
            return false;
        }

        if (! Cache::getStore() instanceof LockProvider) {
            throw new LogicException('Step-up needs a cache store that supports locks.');
        }

        $key = $this->grantKey($guard, $principal, $action, $target);

        // Non-blocking: if another request holds the lock, it is consuming this grant; refuse.
        return (bool) Cache::lock($this->lockName($guard, $action, $target), 10)
            ->get(fn (): bool => Cache::pull($key) === true);
    }

    /** The lock guarding one principal's grant for an action and target. */
    public function lockName(string $guard, string $action, string|int|null $target): string
    {
        $principal = Auth::guard($guard)->user();

        return $this->grantKey($guard, $principal, $action, $target).':lock';
    }

    private function throttle(string $guard, Authenticatable $principal): void
    {
        $key = 'step-up:attempts:'.hash('sha256', $guard.'|'.$principal->getAuthIdentifier());

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS_PER_MINUTE)) {
            throw new ThrottleRequestsException('Too many one-time code attempts. Try again in a minute.');
        }

        RateLimiter::hit($key, 60);
    }

    private function grantKey(string $guard, ?Authenticatable $principal, string $action, string|int|null $target): string
    {
        return 'step-up:grant:'.hash('sha256', json_encode([
            session()->getId(),
            $guard,
            $principal?->getAuthIdentifier(),
            $action,
            $target === null ? null : (string) $target,
        ], JSON_THROW_ON_ERROR));
    }

    private function appAuthentication(): AppAuthentication
    {
        return AppAuthentication::make();
    }
}
