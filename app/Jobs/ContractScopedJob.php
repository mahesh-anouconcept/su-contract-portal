<?php

namespace App\Jobs;

/**
 * A queued job that works inside one contract. It carries the contract id and record ids as
 * plain values, never serialised models (those are restored without scopes).
 */
interface ContractScopedJob
{
    public function contractId(): int;

    /**
     * Mark the job as failed (provided by InteractsWithQueue).
     *
     * @param  \Throwable|string|null  $exception
     * @return void
     */
    public function fail($exception = null);
}
