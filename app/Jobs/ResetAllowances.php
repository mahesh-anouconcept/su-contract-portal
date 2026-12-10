<?php

namespace App\Jobs;

use App\Allowances\Allowances;
use App\Jobs\Middleware\WithContractContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The daily allowance reset for one contract (Allowances::runResets), 500 accounts at a time so it
 * fits a cPanel cron run. If more remain, it queues itself again. The contract id is carried and
 * set as the context while it runs (WithContractContext).
 */
class ResetAllowances implements ContractScopedJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const BATCH = 500;

    public int $timeout = 45;

    public function __construct(private readonly int $contractId) {}

    public function contractId(): int
    {
        return $this->contractId;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [app(WithContractContext::class)];
    }

    public function handle(Allowances $allowances): void
    {
        if ($allowances->runResets(self::BATCH)) {
            self::dispatch($this->contractId);
        }
    }
}
