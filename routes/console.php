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
