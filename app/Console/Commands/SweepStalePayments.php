<?php

namespace App\Console\Commands;

use App\Payments\StalePaymentSweep;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('payments:sweep')]
#[Description('Confirm or expire orders that have waited more than 60 minutes for card payment.')]
class SweepStalePayments extends Command
{
    public function handle(StalePaymentSweep $sweep): int
    {
        $this->info("Settled {$sweep->run()} order(s).");

        return self::SUCCESS;
    }
}
