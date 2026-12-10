<?php

namespace App\Shipping;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * An immediate shipment poll, asked for by the ShipStation webhook. It carries nothing from the
 * request. It is global (no contract): ShipmentSync finds each shipment's contract itself, through
 * ShipStationOrderLookup, and clears it afterwards. Only one runs at a time.
 */
class PollShipStation implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 45;

    public int $uniqueFor = 120;

    public function handle(ShipmentSync $sync): void
    {
        $sync->run();
    }
}
