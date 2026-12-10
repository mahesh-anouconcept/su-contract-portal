<?php

namespace App\Console\Commands;

use App\Enums\ContractStatus;
use App\Jobs\PurgeLeavers;
use App\Models\Contract;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('leavers:purge')]
#[Description('Queue the daily removal of leavers’ addresses (90 days) and names and emails (2 years), one job per contract')]
class PurgeLeaversCommand extends Command
{
    public function handle(): int
    {
        $contracts = Contract::query()->where('status', '!=', ContractStatus::Archived->value)->orderBy('id')->pluck('id');

        foreach ($contracts as $id) {
            PurgeLeavers::dispatch((int) $id);
        }

        $this->info("Queued the leavers purge for {$contracts->count()} contracts.");

        return self::SUCCESS;
    }
}
