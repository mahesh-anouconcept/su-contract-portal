<?php

namespace App\Console\Commands;

use App\Shipping\ShipStationOrders;
use App\Shipping\ShipStationSettings;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('shipstation:push')]
#[Description('Send approved orders to ShipStation (every minute)')]
class PushShipStationOrders extends Command
{
    public function handle(ShipStationOrders $orders, ShipStationSettings $settings): int
    {
        if (! $settings->isReady()) {
            $this->warn('ShipStation is not set up (API key, secret and store id). Nothing was sent.');

            return self::SUCCESS;
        }

        $this->info('Sent '.$orders->pushApproved().' orders to ShipStation.');

        return self::SUCCESS;
    }
}
