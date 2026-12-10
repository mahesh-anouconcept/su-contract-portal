<?php

namespace App\Console\Commands;

use App\Payments\PaymentsNotWired;
use App\Payments\RefundSender;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('payments:send-refunds')]
#[Description('Send pending refund requests to Stripe, each exactly once.')]
class SendPendingRefunds extends Command
{
    public function handle(RefundSender $sender): int
    {
        try {
            $this->info("Handled {$sender->sendAll()} refund request(s).");
        } catch (PaymentsNotWired $e) {
            $this->warn($e->getMessage());
        }

        return self::SUCCESS;
    }
}
