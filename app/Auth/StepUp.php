<?php

namespace App\Auth;

use App\Audit\SafeUrlResolver;
use App\Models\Audit;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Request;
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
 * - At most 5 attempts a minute per principal, and only the current code and one step either side
 *   are accepted (a code window of 1).
 * - Escalating lock per guard and principal: 5 failures in 15 minutes lock step-up for 15 minutes,
 *   even for a valid code; 10 failures in an hour also end every session of the person (session
 *   version advanced) and raise a critical log entry for the super admin (no alert mail exists yet).
 * - Every grant and refusal writes an audit row (actor, action, target; never the code).
 *
 * A reusable grant is the one exception to "single use": confirm() with `$grantSeconds` of REUSABLE_SECONDS stores a grant that
 * holds() reads without spending, for 15 minutes, bound to the same session, guard, principal, action and target. It is never
 * extended: after it expires the person gives a new code. requireHeld() refuses (and audits the refusal) when it is gone.
 */
final class StepUp
{
    public const GRANT_SECONDS = 300;

    /** A reusable editing grant (holds() reads it; consume() is not used for it): 15 minutes, never extended. */
    public const REUSABLE_SECONDS = 900;

    public const MAX_ATTEMPTS_PER_MINUTE = 5;

    public const LOCK_AFTER_FAILURES = 5;

    public const LOCK_SECONDS = 900;

    public const END_SESSIONS_AFTER_FAILURES = 10;

    public const END_SESSIONS_WINDOW_SECONDS = 3600;

    public function confirm(string $guard, string $action, string|int|null $target, #[SensitiveParameter] string $code, int $grantSeconds = self::GRANT_SECONDS): bool
    {
        $principal = Auth::guard($guard)->user();

        if (! $principal instanceof HasAppAuthentication) {
            return false;
        }

        // Restore, delete and the other serious actions are never done for a person (R7).
        if ($guard === 'web' && ActingOnBehalf::active()) {
            return false;
        }

        $who = hash('sha256', $guard.'|'.$principal->getAuthIdentifier());

        $this->throttle($who);

        if (Cache::has("step-up:lock:{$who}")) {
            // One audit row per lock period, so a hijacked session cannot flood the audit chain.
            if (Cache::add("step-up:lock-audited:{$who}", true, self::LOCK_SECONDS)) {
                $this->audit($principal, 'step_up_locked', $action, $target);
            }

            throw new ThrottleRequestsException('Too many wrong one-time codes. Code checks are locked for 15 minutes.');
        }

        $secret = $principal->getAppAuthenticationSecret();

        if (blank($secret) || ! $this->appAuthentication()->verifyCode($code, $secret, shouldPreventCodeReuse: true)) {
            $this->audit($principal, 'step_up_refused', $action, $target);
            $this->recordFailure($guard, $who, $principal);

            return false;
        }

        Cache::put($this->grantKey($guard, $principal, $action, $target), true, $grantSeconds);
        $this->audit($principal, 'step_up_granted', $action, $target);

        return true;
    }

    public function consume(string $guard, string $action, string|int|null $target): bool
    {
        $principal = Auth::guard($guard)->user();

        if ($principal === null || ($guard === 'web' && ActingOnBehalf::active())) {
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

    /** Is there a live grant for this session, principal, action and target? Reads it without spending it. */
    public function holds(string $guard, string $action, string|int|null $target): bool
    {
        $principal = Auth::guard($guard)->user();

        if ($principal === null || ($guard === 'web' && ActingOnBehalf::active())) {
            return false;
        }

        return Cache::get($this->grantKey($guard, $principal, $action, $target)) === true;
    }

    /** Writes the audit row for a refused use of a grant (nothing held, expired, or another session's). */
    public function recordRefusal(string $guard, string $action, string|int|null $target): void
    {
        $this->audit(Auth::guard($guard)->user() ?? throw new LogicException('No signed-in person.'), 'step_up_required', $action, $target);
    }

    /** The lock guarding one principal's grant for an action and target. */
    public function lockName(string $guard, string $action, string|int|null $target): string
    {
        $principal = Auth::guard($guard)->user();

        return $this->grantKey($guard, $principal, $action, $target).':lock';
    }

    private function throttle(string $who): void
    {
        $key = "step-up:attempts:{$who}";

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS_PER_MINUTE)) {
            throw new ThrottleRequestsException('Too many one-time code attempts. Try again in a minute.');
        }

        RateLimiter::hit($key, 60);
    }

    private function recordFailure(string $guard, string $who, Authenticatable $principal): void
    {
        // The counters are read, changed and compared under one lock, so parallel failures cannot skip a threshold.
        Cache::lock("step-up:fail-lock:{$who}", 5)->block(3, fn () => $this->countAndEscalate($guard, $who, $principal));
    }

    private function countAndEscalate(string $guard, string $who, Authenticatable $principal): void
    {
        if ($this->countFailure("step-up:fail15:{$who}", self::LOCK_SECONDS) >= self::LOCK_AFTER_FAILURES) {
            Cache::put("step-up:lock:{$who}", true, self::LOCK_SECONDS);
        }

        if ($this->countFailure("step-up:fail60:{$who}", self::END_SESSIONS_WINDOW_SECONDS) >= self::END_SESSIONS_AFTER_FAILURES) {
            Cache::forget("step-up:fail60:{$who}");
            $this->endSessions($guard, $principal);
        }
    }

    private function countFailure(string $key, int $seconds): int
    {
        Cache::add($key, 0, $seconds);

        return (int) Cache::increment($key);
    }

    /** Advances the session version (every session of this person ends on its next request), audits it, and alerts. */
    private function endSessions(string $guard, Authenticatable $principal): void
    {
        if ($principal instanceof Model) {
            DB::transaction(function () use ($principal): void {
                $stored = (int) $principal->newQuery()->whereKey($principal->getKey())->lockForWrite()->value('session_version');
                $principal->forceFill(['session_version' => $stored + 1])->save();
                $this->audit($principal, 'step_up_sessions_ended', null, null);
            });
        }

        Log::critical('Step-up code guessing: 10 wrong codes in an hour. The person\'s sessions were ended. Tell the super admin.', [
            'guard' => $guard,
            'principal_id' => $principal->getAuthIdentifier(),
        ]);
    }

    /** One audit row for a grant, refusal, lock or session end. Never holds the code. */
    private function audit(Authenticatable $principal, string $event, ?string $action, string|int|null $target): void
    {
        if (! $principal instanceof Model) {
            return;
        }

        DB::transaction(fn () => Audit::query()->create([
            'contract_id' => null,
            'user_type' => $principal->getMorphClass(),
            'user_id' => $principal->getAuthIdentifier(),
            'event' => $event,
            'auditable_type' => $principal->getMorphClass(),
            'auditable_id' => $principal->getKey(),
            'old_values' => [],
            'new_values' => array_filter(['action' => $action, 'target' => $target === null ? null : (string) $target], fn ($v) => $v !== null),
            'url' => SafeUrlResolver::current(),
            'ip_address' => Request::ip(),
            'user_agent' => Request::userAgent(),
        ]));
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
        return AppAuthentication::make()->codeWindow(1);
    }
}
