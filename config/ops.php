<?php

return [
    /*
    | Receives operations alerts only while no active super admin exists (fresh install).
    */
    'alert_fallback_email' => env('OPS_ALERT_EMAIL'),

    /*
    | Queue health: fail when a job has waited longer than this many minutes (the cron worker runs
    | every minute, so anything older means the worker or cron has stopped).
    */
    'queue_backlog_max_wait_minutes' => (int) env('OPS_QUEUE_MAX_WAIT_MINUTES', 10),

    /*
    | Failed jobs: fail at this many rows in failed_jobs.
    */
    'failed_jobs_max' => (int) env('OPS_FAILED_JOBS_MAX', 1),

    /*
    | Disk: fail above this percent used.
    */
    'disk_used_max_percent' => (int) env('OPS_DISK_USED_MAX_PERCENT', 85),

    /*
    | The cron worker's per-job timeout in seconds. Must stay below the queue's retry_after.
    */
    'queue_job_timeout' => 60,

    /*
    | Exported files (CSV of people's names) are deleted, with their records, after this many hours.
    */
    'export_retention_hours' => (int) env('OPS_EXPORT_RETENTION_HOURS', 24),
];
