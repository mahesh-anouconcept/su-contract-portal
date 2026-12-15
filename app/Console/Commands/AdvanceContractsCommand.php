<?php

namespace App\Console\Commands;

use App\ContractEngine\ContractLifecycle;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('contracts:advance')]
#[Description('Move contracts to Ending and Ended on their dates (Sydney time), and cancel the open orders of ended contracts')]
class AdvanceContractsCommand extends Command
{
    public function handle(ContractLifecycle $lifecycle): int
    {
        $done = $lifecycle->run();

        $this->info("Contracts changed: {$done['changed']}. Orders cancelled: {$done['cancelled']}.");

        return self::SUCCESS;
    }
}
