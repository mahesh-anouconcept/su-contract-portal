<?php

namespace App\Jobs\Middleware;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Enums\ContractStatus;
use App\Exceptions\MissingContractContext;
use App\Models\Contract;
use App\Models\Membership;
use App\Support\ContractContext;
use Closure;

/**
 * Runs one of Filament's export jobs inside the contract the export was started in, and only
 * while the person who started it is still an active member holding the permission the export
 * needs. A missing or archived contract, or a person who lost access since, fails the job and
 * exports nothing. The previous context is restored afterwards, even if the job fails.
 */
class WithExportContext
{
    public function __construct(private readonly int $contractId, private readonly string $permission) {}

    /** @param  object  $job  a Filament export job (it has getExport() and fail()) */
    public function handle(object $job, Closure $next): mixed
    {
        $context = app(ContractContext::class);
        $contract = Contract::query()->find($this->contractId);

        if ($contract === null || $contract->status === ContractStatus::Archived) {
            $job->fail(new MissingContractContext("Export refused: contract [{$this->contractId}] is missing or archived."));

            return null;
        }

        // run() puts the previous context back afterwards (none, in a queue worker), even on failure.
        return $context->run($contract, function () use ($job, $next): mixed {
            $member = Membership::query()->where('user_id', $job->getExport()->user_id)->first();

            if ($member === null || ! $member->isActive() || ! app(ClientAccess::class)->can($member, $this->permission)) {
                $job->fail(new MissingContractContext('Export refused: the person who asked for it no longer has access.'));

                return null;
            }

            return $next($job);
        });
    }
}
