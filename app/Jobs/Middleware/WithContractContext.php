<?php

namespace App\Jobs\Middleware;

use App\Enums\ContractStatus;
use App\Exceptions\MissingContractContext;
use App\Jobs\ContractScopedJob;
use App\Models\Contract;
use App\Support\ContractContext;
use Closure;

/** Sets the job's contract before it runs and clears it afterwards, even if the job fails. */
class WithContractContext
{
    public function __construct(private ContractContext $context) {}

    public function handle(ContractScopedJob $job, Closure $next): mixed
    {
        $contract = Contract::query()->find($job->contractId());

        if ($contract === null || $contract->status === ContractStatus::Archived) {
            if (method_exists($job, 'fail')) {
                $job->fail(new MissingContractContext("Job refused: contract [{$job->contractId()}] is missing or archived."));
            }

            return null;
        }

        try {
            return $this->context->run($contract, fn () => $next($job));
        } finally {
            $this->context->clear();
        }
    }
}
