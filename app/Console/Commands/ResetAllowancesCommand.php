<?php

namespace App\Console\Commands;

use App\Enums\ContractStatus;
use App\Jobs\ResetAllowances;
use App\Models\Contract;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('allowances:reset')]
#[Description('Queue the daily allowance reset for every running contract (scheduled at 03:30 Australia/Sydney)')]
class ResetAllowancesCommand extends Command
{
    public function handle(): int
    {
        $contracts = Contract::query()->whereIn('status', [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended])->orderBy('id')->pluck('id');

        foreach ($contracts as $id) {
            ResetAllowances::dispatch((int) $id);
        }

        $this->info("Queued allowance resets for {$contracts->count()} contracts.");

        return self::SUCCESS;
    }
}
