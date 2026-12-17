<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PragmaRX\Google2FAQRCode\Google2FA;
use Tests\Support\FakeStripe;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => FakeStripe::install()) // no feature test can reach Stripe, even with real keys in .env
    ->in('Feature');

/** One-time codes follow the test clock (travel()), so a test can move on to the next code. */
class ClockedGoogle2FA extends Google2FA
{
    public function getTimestamp()
    {
        return (int) (Carbon::now()->getTimestamp() / $this->keyRegeneration);
    }
}

pest()->beforeEach(fn () => app()->bind(Google2FA::class, fn () => new ClockedGoogle2FA))->in('Feature');

/** Field groups are locked by default in the app. Most feature tests edit groups without the unlock step, so they start unlocked; the lock tests turn the default back on. */
pest()->beforeEach(fn () => config(['ops.field_groups_locked_by_default' => false]))->in('Feature');

/*
 * Test helpers live in tests/Helpers, one file per area. A feature adds its own file there, so two
 * features never edit the same lines of this one.
 */
foreach (glob(__DIR__.'/Helpers/*.php') ?: [] as $helpers) {
    require_once $helpers;
}
