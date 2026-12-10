<?php

use App\Support\Ops\HealthNotifiable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Facades\Health;
use Spatie\Health\Notifications\CheckFailedNotification;

function runHealthChecks(): void
{
    Artisan::call('health:check');
}

beforeEach(function () {
    Cache::flush();
    config(['health.notifications.throttle_notifications_for_minutes' => 0]);
    // Only the checks under test fail; heartbeat is fresh unless a test says otherwise.
    Artisan::call('health:schedule-check-heartbeat');
});

function addJob(int $availableAtMinutesAgo): void
{
    DB::table('jobs')->insert([
        'queue' => 'default', 'payload' => '{}', 'attempts' => 0,
        'available_at' => now()->subMinutes($availableAtMinutesAgo)->timestamp,
        'created_at' => now()->timestamp,
    ]);
}

it('alerts the super admin at once when the cron heartbeat has stopped', function () {
    Notification::fake();
    superAdmin(['email' => 'boss@example.com']);
    $this->travel(10)->minutes();

    runHealthChecks();

    Notification::assertSentTo(app(HealthNotifiable::class), CheckFailedNotification::class);
});

it('stays quiet when every check passes', function () {
    Notification::fake();
    superAdmin();

    runHealthChecks();

    Notification::assertNothingSent();
});

it('fails the queue check when a job has waited too long', function () {
    Notification::fake();
    addJob(30);

    runHealthChecks();

    Notification::assertSentTo(app(HealthNotifiable::class), CheckFailedNotification::class, function ($notification) {
        return collect($notification->results)->contains(fn ($r) => str_contains($r->check->getName(), 'QueueBacklog'));
    });
});

it('passes the queue check for a fresh job', function () {
    Notification::fake();
    addJob(1);

    runHealthChecks();

    Notification::assertNothingSent();
});

it('fails when a job has failed', function () {
    Notification::fake();
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
        'payload' => '{}', 'exception' => 'x', 'failed_at' => now(),
    ]);

    runHealthChecks();

    Notification::assertSentTo(app(HealthNotifiable::class), CheckFailedNotification::class);
});

it('fails when the disk is nearly full', function () {
    Notification::fake();
    config(['ops.disk_used_max_percent' => 0]);
    // The check reads the limit when it is registered, so register again with the new limit.
    Health::clearChecks();
    Health::checks([
        UsedDiskSpaceCheck::new()->failWhenUsedSpaceIsAbovePercentage(0),
    ]);

    runHealthChecks();

    Notification::assertSentTo(app(HealthNotifiable::class), CheckFailedNotification::class);
});

it('sends the alert immediately, not through the queue', function () {
    expect(new CheckFailedNotification([]))->not->toBeInstanceOf(ShouldQueue::class);

    Queue::fake();
    config(['mail.default' => 'array']);
    superAdmin(['email' => 'boss@example.com']);
    $this->travel(10)->minutes();

    runHealthChecks();

    Queue::assertNothingPushed();
    $sent = Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($sent)->toHaveCount(1)
        ->and($sent->first()->getEnvelope()->getRecipients()[0]->getAddress())->toBe('boss@example.com');
});

it('routes alerts to every active super admin', function () {
    superAdmin(['email' => 'a@example.com']);
    superAdmin(['email' => 'b@example.com']);
    staffMember(['email' => 'desk@example.com']);

    expect(app(HealthNotifiable::class)->routeNotificationForMail())
        ->toEqualCanonicalizing(['a@example.com', 'b@example.com']);
});

it('falls back to OPS_ALERT_EMAIL while no super admin exists', function () {
    config(['ops.alert_fallback_email' => 'owner@example.com']);

    expect(app(HealthNotifiable::class)->routeNotificationForMail())->toBe(['owner@example.com']);
});

it('emails the same failed job once a day, not every check', function () {
    Notification::fake();
    superAdmin(['email' => 'boss@example.com']);
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Illuminate\Support\Str::uuid(), 'connection' => 'database', 'queue' => 'default',
        'payload' => '{}', 'exception' => 'x', 'failed_at' => now(),
    ]);

    runHealthChecks();
    runHealthChecks();
    Notification::assertSentTimes(CheckFailedNotification::class, 1);

    $this->travel(25)->hours();
    Artisan::call('health:schedule-check-heartbeat');
    runHealthChecks();
    Notification::assertSentTimes(CheckFailedNotification::class, 2);
});
