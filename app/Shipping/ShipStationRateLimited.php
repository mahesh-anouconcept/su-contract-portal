<?php

namespace App\Shipping;

use RuntimeException;

/** ShipStation answered 429 (about 40 calls a minute). The run stops and the next one resumes. */
final class ShipStationRateLimited extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds = 60)
    {
        parent::__construct('ShipStation asked us to slow down.');
    }
}
