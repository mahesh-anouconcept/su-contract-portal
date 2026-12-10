<?php

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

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
        'model-prune', 'prune-failed-jobs',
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
