<?php

namespace App\Shipping;

/**
 * A tracking page address for a carrier we know, or null. ShipStation V1 gives only the carrier code
 * and the number, so the address is built here from a fixed template and the number is checked
 * (letters and numbers only) and URL-encoded. An unknown carrier shows the number without a link.
 */
final class TrackingLink
{
    private const TEMPLATES = [
        'australia_post' => 'https://auspost.com.au/mypost/track/#/details/',
        'ups' => 'https://www.ups.com/track?tracknum=',
        'ups_walleted' => 'https://www.ups.com/track?tracknum=',
        'fedex' => 'https://www.fedex.com/fedextrack/?trknbr=',
        'dhl_express' => 'https://www.dhl.com/au-en/home/tracking.html?tracking-id=',
    ];

    public static function for(?string $carrierCode, ?string $trackingNumber): ?string
    {
        $template = self::TEMPLATES[(string) $carrierCode] ?? null;

        if ($template === null || $trackingNumber === null || preg_match('/^[A-Za-z0-9]{6,40}$/', $trackingNumber) !== 1) {
            return null;
        }

        return $template.rawurlencode($trackingNumber);
    }
}
