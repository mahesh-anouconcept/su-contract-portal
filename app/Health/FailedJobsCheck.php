<?php

namespace App\Health;

use Illuminate\Support\Facades\DB;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/** Fails when failed_jobs holds the configured number of rows or more. */
final class FailedJobsCheck extends Check
{
    public function run(): Result
    {
        $max = (int) config('ops.failed_jobs_max');
        $count = DB::table(config('queue.failed.table', 'failed_jobs'))->count();

        $result = Result::make()->meta(['failed_jobs' => $count]);

        return $count >= $max
            ? $result->failed("{$count} failed jobs (limit {$max}).")
            : $result->ok('No failed jobs.');
    }
}
