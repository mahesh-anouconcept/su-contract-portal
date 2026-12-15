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
Schedule::command('backup:run')->name('backup-run')->dailyAt('01:00')->timezone('Australia/Sydney')->withoutOverlapping(120)->runInBackground();
Schedule::command('backup:clean')->name('backup-clean')->dailyAt('01:30')->timezone('Australia/Sydney')->withoutOverlapping(60);
Schedule::command('backup:monitor')->name('backup-monitor')->dailyAt('03:00')->timezone('Australia/Sydney')->withoutOverlapping(60);

// Prune: old health results (Spatie's model is outside app/Models, so it is named explicitly)
// and failed-job rows older than 30 days (weekly). The audit table is never pruned (append-only).
Schedule::command('model:prune', ['--model' => [HealthCheckResultHistoryItem::class]])->name('model-prune')->dailyAt('03:30')->timezone('Australia/Sydney')->withoutOverlapping(60);
Schedule::command('queue:prune-failed --hours=720')->name('prune-failed-jobs')->weeklyOn(0, '03:35')->timezone('Australia/Sydney')->withoutOverlapping(60);

// Task F1: exported files hold people's names, so they are removed after a short retention (config ops.export_retention_hours).
Schedule::command('exports:prune')->name('exports-prune')->hourly()->withoutOverlapping(30);

// Task 12A: allowance resets. 03:30, because 02:00 doesn't exist on the daylight-saving change day.
Schedule::command('allowances:reset')->name('allowances-reset')->dailyAt('03:30')->timezone('Australia/Sydney')->withoutOverlapping();

// Task 12B: approvals past their time, and orders stuck waiting for payment.
Schedule::command('orders:expire')->name('orders-expire')->hourly()->withoutOverlapping();
// Task 14: cPanel has no workers, so both run from cron's schedule:run. A crash never loses or
// repeats a refund (see App\Payments\RefundSender), and the sweep covers missed webhooks.
Schedule::command('payments:send-refunds')->name('payments-send-refunds')->everyMinute()->withoutOverlapping(5);
Schedule::command('payments:sweep')->name('payments-sweep')->everyMinute()->withoutOverlapping(5);

// Task 15: employer invoices. 04:00 Sydney, clear of the 02:00-03:00 daylight-saving change. Queues one run per contract (see App\Invoicing\InvoiceGenerator).
Schedule::command('invoices:bill')->name('invoices-bill')->dailyAt('04:00')->timezone('Australia/Sydney')->withoutOverlapping();
// Task 16A: ShipStation. Orders go out every minute and shipments are read every 5 minutes (the webhook only asks for a poll
// sooner). Delivered runs daily at 04:30 Sydney time: 02:00 does not exist on the daylight-saving change day, 04:30 always does.
Schedule::command('shipstation:push')->name('shipstation-push')->everyMinute()->withoutOverlapping(5);
Schedule::command('shipstation:sync')->name('shipstation-sync')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('orders:mark-delivered')->name('orders-mark-delivered')->dailyAt('04:30')->timezone('Australia/Sydney')->withoutOverlapping(60);
// Task 11C: leavers' saved addresses go after 90 days, their names and emails after 2 years. 03:45 Sydney, clear of the daylight-saving gap.
Schedule::command('leavers:purge')->name('leavers-purge')->dailyAt('03:45')->timezone('Australia/Sydney')->withoutOverlapping();

// Task G2: contract life cycle. 00:15 Sydney, clear of the daylight-saving gap: contracts move to Ending and Ended on their dates, and ended contracts' open orders are cancelled. Safe to repeat.
Schedule::command('contracts:advance')->name('contracts-advance')->dailyAt('00:15')->timezone('Australia/Sydney')->withoutOverlapping();
