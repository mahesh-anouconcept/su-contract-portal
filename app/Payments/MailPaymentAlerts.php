<?php

namespace App\Payments;

use App\Payments\Ports\PaymentAlerts;
use App\Security\SecurityAlerts;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Payment alerts: a critical log line and a queued email to the super admins, at most one email per
 * kind every 15 minutes (SecurityAlerts). A failed email is reported and never stops the payment code.
 */
final class MailPaymentAlerts implements PaymentAlerts
{
    public function raise(string $kind, array $context): void
    {
        Log::critical("Payment alert: {$kind}", $context);

        $lines = ['Kind: '.$kind];
        foreach ($context as $name => $value) {
            $lines[] = $name.': '.(is_scalar($value) ? (string) $value : '');
        }

        try {
            SecurityAlerts::raise('payment:'.$kind, 'Payment needs a person: '.$kind, $lines);
        } catch (Throwable $failed) {
            report($failed);
        }
    }
}
