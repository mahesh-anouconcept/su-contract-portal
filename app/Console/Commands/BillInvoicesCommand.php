<?php

namespace App\Console\Commands;

use App\Enums\ContractStatus;
use App\Jobs\BillContract;
use App\Models\Contract;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('invoices:bill')]
#[Description('Queue the daily invoice run for every contract that is running, paused or has ended (orders delivered before it ended are still billed)')]
class BillInvoicesCommand extends Command
{
    public function handle(): int
    {
        $contracts = Contract::query()->whereIn('status', [ContractStatus::Live, ContractStatus::Ending, ContractStatus::Suspended, ContractStatus::Ended])->orderBy('id')->pluck('id');

        foreach ($contracts as $id) {
            BillContract::dispatch((int) $id);
        }

        $this->info("Queued the invoice run for {$contracts->count()} contracts.");

        return self::SUCCESS;
    }
}
