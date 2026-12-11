<?php

namespace App\Jobs;

use App\Jobs\Middleware\WithContractContext;
use App\People\PersonalData;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * The daily removal of leavers' personal data for one contract (PersonalData::purgeDue). The
 * contract id is carried and set as the context while it runs (WithContractContext). If a run
 * hit its limit it queues itself again; a run with nothing left to do changes nothing.
 */
class PurgeLeavers implements ContractScopedJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const BATCH = 200;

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

    public function handle(PersonalData $data): void
    {
        $done = $data->purgeDue(self::BATCH);

        if ($done['addresses'] >= self::BATCH || $done['people'] >= self::BATCH) {
            self::dispatch($this->contractId);
        }
    }
}
