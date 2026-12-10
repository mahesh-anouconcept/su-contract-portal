<?php

namespace App\Payments\Ports;

/** Tells Southern Uniforms staff that money needs a person's attention. */
interface PaymentAlerts
{
    /**
     * @param  array<string, scalar|null>  $context  ids and amounts only, never card or customer data
     */
    public function raise(string $kind, array $context): void;
}
