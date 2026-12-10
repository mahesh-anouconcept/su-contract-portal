<?php

namespace App\Health;

use Illuminate\Support\Facades\DB;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/** Fails when the oldest waiting job has waited too long: cron or the queue worker has stopped. */
final class QueueBacklogCheck extends Check
{
    public function run(): Result
    {
        $maxMinutes = (int) config('ops.queue_backlog_max_wait_minutes');

        $oldest = DB::table(config('queue.connections.database.table', 'jobs'))
            ->whereNull('reserved_at')
            ->min('available_at');

        $result = Result::make()->meta(['max_wait_minutes' => $maxMinutes]);

        if ($oldest === null) {
            return $result->ok('The queue is empty.');
        }

        $waitedMinutes = (int) floor((now()->timestamp - (int) $oldest) / 60);

        return $waitedMinutes > $maxMinutes
            ? $result->failed("The oldest job has waited {$waitedMinutes} minutes (limit {$maxMinutes}).")
            : $result->ok("The oldest job has waited {$waitedMinutes} minutes.");
    }
}
