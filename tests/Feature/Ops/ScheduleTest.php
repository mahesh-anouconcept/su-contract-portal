<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spatie\Health\Models\HealthCheckResultHistoryItem;

/** @return array<string, Event> keyed by the entry's name */
function scheduledEvents(): array
{
    $events = [];
    foreach (app(Schedule::class)->events() as $event) {
        $events[$event->description] = $event;
    }

    return $events;
}

it('has every expected schedule entry', function () {
    expect(array_keys(scheduledEvents()))->toEqualCanonicalizing([
        'queue-work', 'health-heartbeat', 'health-check',
        'backup-run', 'backup-clean', 'backup-monitor',
        'model-prune', 'prune-failed-jobs', 'exports-prune',
        'allowances-reset', 'invoices-bill', 'orders-expire', 'payments-send-refunds', 'payments-sweep', 'leavers-purge',
        'shipstation-push', 'shipstation-sync', 'orders-mark-delivered', 'contracts-advance',
    ]);
});

it('drains the queue each minute without overlapping and without a worker', function () {
    $event = scheduledEvents()['queue-work'];

    expect($event->command)->toContain('queue:work --stop-when-empty --max-time=50')
        ->and($event->expression)->toBe('* * * * *')
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($event->runInBackground)->toBeTrue();
});

it('keeps the job timeout and the max time below the queue retry_after', function () {
    $retryAfter = (int) config('queue.connections.database.retry_after');

    expect(config('ops.queue_job_timeout'))->toBeLessThan($retryAfter);
    expect(scheduledEvents()['queue-work']->command)->toContain('--timeout='.config('ops.queue_job_timeout'));
});

it('never lets backup, health or prune entries overlap themselves', function (string $name) {
    expect(scheduledEvents()[$name]->withoutOverlapping)->toBeTrue();
})->with(['queue-work', 'health-check', 'backup-run', 'backup-clean', 'backup-monitor', 'model-prune', 'prune-failed-jobs']);

it('runs nightly jobs in Sydney time', function (string $name) {
    expect(scheduledEvents()[$name]->timezone)->toBe('Australia/Sydney');
})->with(['backup-run', 'backup-clean', 'backup-monitor', 'model-prune']);

it('beats the cron heartbeat every minute and checks health every five', function () {
    expect(scheduledEvents()['health-heartbeat']->expression)->toBe('* * * * *')
        ->and(scheduledEvents()['health-check']->expression)->toBe('*/5 * * * *');
});

it('prunes failed jobs weekly', function () {
    expect(scheduledEvents()['prune-failed-jobs']->expression)->toMatch('/^\d+ \d+ \* \* 0$/')
        ->and(scheduledEvents()['prune-failed-jobs']->command)->toContain('queue:prune-failed');
});

it('runs backup and clean before the 02:00 daylight-saving gap', function () {
    expect(scheduledEvents()['backup-run']->expression)->toBe('0 1 * * *')
        ->and(scheduledEvents()['backup-clean']->expression)->toBe('30 1 * * *')
        ->and(scheduledEvents()['backup-monitor']->expression)->toBe('0 3 * * *');
});

it('prunes the Spatie health result history with model:prune', function () {
    expect(scheduledEvents()['model-prune']->command)->toContain('--model=')
        ->toContain('HealthCheckResultHistoryItem');
});

it('deletes old health result rows when model:prune runs', function () {
    $make = fn (string $created) => HealthCheckResultHistoryItem::query()->create([
        'check_name' => 'x', 'check_label' => 'x', 'status' => 'ok', 'batch' => (string) Str::uuid(),
        'ended_at' => now(), 'meta' => [], 'created_at' => $created, 'updated_at' => $created,
    ]);
    $old = $make(now()->subDays(60)->toDateTimeString());
    $new = $make(now()->toDateTimeString());

    $this->artisan('model:prune', ['--model' => [HealthCheckResultHistoryItem::class]])->assertSuccessful();

    expect(HealthCheckResultHistoryItem::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(HealthCheckResultHistoryItem::query()->whereKey($new->id)->exists())->toBeTrue();
});

it('pings the dead-man\'s-switch URL from config when the cron heartbeat is fresh', function () {
    Http::fake();
    config(['health.schedule.heartbeat_url' => 'https://heartbeat.example.com/ping/abc']);
    Artisan::call('health:schedule-check-heartbeat');

    Artisan::call('health:check');

    Http::assertSent(fn ($request) => $request->url() === 'https://heartbeat.example.com/ping/abc');
});

it('documents SCHEDULE_HEARTBEAT_URL in .env.example', function () {
    expect(file_get_contents(base_path('.env.example')))->toContain('SCHEDULE_HEARTBEAT_URL=');
});
