<?php

namespace App\Console\Commands;

use App\Enums\ContractStatus;
use App\Jobs\ExpireOrders;
use App\Models\Contract;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('orders:expire')]
#[Description('Queue the hourly order expiry (approvals past their time, stale payments) for every running contract')]
class ExpireOrdersCommand extends Command
{
    public function handle(): int
    {
        $contracts = Contract::query()->whereIn('status', [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended])->orderBy('id')->pluck('id');

        foreach ($contracts as $id) {
            ExpireOrders::dispatch((int) $id);
        }

        $this->info("Queued order expiry for {$contracts->count()} contracts.");

        return self::SUCCESS;
    }
}
