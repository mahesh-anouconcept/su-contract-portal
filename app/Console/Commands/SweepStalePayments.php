<?php

namespace App\Console\Commands;

use App\Payments\PaymentsNotWired;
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
        try {
            $this->info("Settled {$sweep->run()} order(s).");
        } catch (PaymentsNotWired $e) {
            $this->warn($e->getMessage());
        }

        return self::SUCCESS;
    }
}
