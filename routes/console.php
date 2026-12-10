<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Spatie\Health\Models\HealthCheckResultHistoryItem;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| The schedule. cPanel cron runs `php artisan schedule:run` every minute and nothing else:
| there are no long-running workers (AGENTS.md). Times are Australia/Sydney.
*/

// Queue: drain, then stop. Ends before the next cron tick. The job timeout stays below the
// queue's retry_after (config/queue.php), or a slow job would be picked up twice.
Schedule::command(sprintf(
    'queue:work --stop-when-empty --max-time=50 --timeout=%d',
    config('ops.queue_job_timeout'),
))->name('queue-work')->everyMinute()->withoutOverlapping(5)->runInBackground();

// Heartbeat for the "cron ran" health check. If cron stops, the heartbeat goes stale and an alert is emailed.
Schedule::command('health:schedule-check-heartbeat')->name('health-heartbeat')->everyMinute();

// Run all health checks. Failures email the super admins at once (not queued).
Schedule::command('health:check')->name('health-check')->everyFiveMinutes()->withoutOverlapping(10);

// Nightly backup (01:00 and 01:30 Sydney, clear of the 02:00-03:00 daylight-saving change; files plus, if configured, the database), then trim old local copies, then verify.
Schedule::command('backup:run')->name('backup-run')->dailyAt('01:00')->timezone('Australia/Sydney')->withoutOverlapping(120);
Schedule::command('backup:clean')->name('backup-clean')->dailyAt('01:30')->timezone('Australia/Sydney')->withoutOverlapping(60);
Schedule::command('backup:monitor')->name('backup-monitor')->dailyAt('03:00')->timezone('Australia/Sydney')->withoutOverlapping(60);

// Prune: old health results (Spatie's model is outside app/Models, so it is named explicitly)
// and failed-job rows older than 30 days (weekly). The audit table is never pruned (append-only).
Schedule::command('model:prune', ['--model' => [HealthCheckResultHistoryItem::class]])->name('model-prune')->dailyAt('03:30')->timezone('Australia/Sydney')->withoutOverlapping(60);
Schedule::command('queue:prune-failed --hours=720')->name('prune-failed-jobs')->weeklyOn(0, '03:35')->timezone('Australia/Sydney')->withoutOverlapping(60);
