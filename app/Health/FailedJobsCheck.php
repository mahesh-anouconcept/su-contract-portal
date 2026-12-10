<?php

namespace App\Health;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/** Fails when failed_jobs holds the configured number of rows or more. Repeat alerts for the same newest failed job wait 24 hours. */
final class FailedJobsCheck extends Check
{
    public function run(): Result
    {
        $max = (int) config('ops.failed_jobs_max');
        $count = DB::table(config('queue.failed.table', 'failed_jobs'))->count();

        $result = Result::make()->meta(['failed_jobs' => $count]);

        if ($count < $max) {
            return $result->ok('No failed jobs.');
        }

        // The same failed job emails once a day. Cache::add is true only for the first caller in the window.
        $newestId = (int) DB::table(config('queue.failed.table', 'failed_jobs'))->max('id');
        $message = "{$count} failed jobs (limit {$max}).";

        return Cache::add('ops:failed-jobs-alert:'.$newestId, true, now()->addDay())
            ? $result->failed($message)
            : $result->warning($message.' Already alerted in the last 24 hours.');
    }
}
