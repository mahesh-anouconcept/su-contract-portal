<?php

namespace App\Payments;

use App\Payments\Ports\PaymentAlerts;
use Illuminate\Support\Facades\Log;

/** The default alert: a critical log line. The staff email alert is wired in 11A. */
final class LogPaymentAlerts implements PaymentAlerts
{
    public function raise(string $kind, array $context): void
    {
        Log::critical("Payment alert: {$kind}", $context);
    }
}
