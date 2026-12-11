<?php

namespace Tests\Support;

use App\Payments\Ports\PaymentAlerts;

class RecordingAlerts implements PaymentAlerts
{
    /** @var list<string> */
    public array $kinds = [];

    /** @var list<array<string, mixed>> */
    public array $contexts = [];

    public function raise(string $kind, array $context): void
    {
        $this->kinds[] = $kind;
        $this->contexts[] = $context;
    }
}
