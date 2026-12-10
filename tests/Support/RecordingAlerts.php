<?php

namespace Tests\Support;

use App\Payments\Ports\PaymentAlerts;

class RecordingAlerts implements PaymentAlerts
{
    /** @var list<string> */
    public array $kinds = [];

    public function raise(string $kind, array $context): void
    {
        $this->kinds[] = $kind;
    }
}
