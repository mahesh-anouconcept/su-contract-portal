<?php

namespace App\Console\Commands;

use App\Shipping\ShipmentSync;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('shipstation:sync')]
#[Description('Read new shipments from ShipStation (every 5 minutes)')]
class SyncShipStationShipments extends Command
{
    public function handle(ShipmentSync $sync): int
    {
        $this->info('Shipment sync: '.$sync->run().'.');

        return self::SUCCESS;
    }
}
