<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Task 12A: allowance resets. 03:30, because 02:00 doesn't exist on the daylight-saving change day.
Schedule::command('allowances:reset')->dailyAt('03:30')->timezone('Australia/Sydney')->withoutOverlapping();

// Task 12B: approvals past their time, and orders stuck waiting for payment.
Schedule::command('orders:expire')->hourly()->withoutOverlapping();
// Task 14: cPanel has no workers, so both run from cron's schedule:run. A crash never loses or
// repeats a refund (see App\Payments\RefundSender), and the sweep covers missed webhooks.
Schedule::command('payments:send-refunds')->everyMinute()->withoutOverlapping(5);
Schedule::command('payments:sweep')->everyMinute()->withoutOverlapping(5);
