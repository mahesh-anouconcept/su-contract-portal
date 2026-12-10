<?php

namespace App\Shipping;

use App\Settings\Integrations;

/**
 * The ShipStation credentials and options, as the super admin saved them (Task 21). Missing
 * settings never block work: every ShipStation step asks isReady() first and skips with a notice.
 */
final class ShipStationSettings
{
    public function __construct(private readonly Integrations $integrations) {}

    /** A key, secret and store are all set. */
    public function isReady(): bool
    {
        return $this->integrations->has('shipstation.api_key')
            && $this->integrations->has('shipstation.api_secret')
            && $this->storeId() !== null;
    }

    public function storeId(): ?string
    {
        $id = $this->integrations->get('shipstation.store_id');

        return $id !== null && ctype_digit($id) ? $id : null;
    }

    /** The webhook token, or null if none was made yet. */
    public function webhookToken(): ?string
    {
        return $this->integrations->get('shipstation.webhook_token');
    }

    /** @return array{0: string, 1: string} the API key and secret */
    public function credentials(): array
    {
        $key = $this->integrations->get('shipstation.api_key');
        $secret = $this->integrations->get('shipstation.api_secret');

        if ($key === null || $secret === null) {
            throw new ShipStationFailed('ShipStation keys are not set.');
        }

        return [$key, $secret];
    }
}
