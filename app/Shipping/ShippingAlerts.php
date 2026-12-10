<?php

namespace App\Shipping;

use App\Notifications\SystemAlert;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the super admin about a shipping problem that needs a person (a voided shipment, a shipment
 * the portal could not apply). The text holds order numbers only, never names or addresses. A failed
 * alert is logged and never stops the sync.
 */
final class ShippingAlerts
{
    /** @param  list<string>  $lines */
    public function raise(string $subject, array $lines): void
    {
        Log::warning("Shipping alert: {$subject}", ['lines' => $lines]);

        try {
            SystemAlert::send($subject, $lines);
        } catch (Throwable $failed) {
            report($failed);
        }
    }
}
