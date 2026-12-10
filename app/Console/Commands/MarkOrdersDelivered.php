<?php

namespace App\Console\Commands;

use App\Shipping\DeliveredSweep;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('orders:mark-delivered')]
#[Description('Move shipped orders to delivered once enough days have passed since their last shipment (daily)')]
class MarkOrdersDelivered extends Command
{
    public function handle(DeliveredSweep $sweep): int
    {
        $this->info('Marked '.$sweep->run().' orders as delivered.');

        return self::SUCCESS;
    }
}
