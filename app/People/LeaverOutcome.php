<?php

namespace App\People;

/**
 * What marking a person as a leaver did (or would do, for the confirm step). Ids only: nothing
 * here is personal data, so it can be written to the audit row as it is.
 */
final readonly class LeaverOutcome
{
    /**
     * @param  list<int>  $cancelledOrders  orders ended through OrderExits (allowance released, card lines refunded)
     * @param  list<int>  $warehouseOrders  orders already with the warehouse: left for staff to decide
     * @param  list<int>  $reroutedOrders  orders whose open client step went to Southern Uniforms
     */
    public function __construct(
        public bool $changed,
        public array $cancelledOrders = [],
        public array $warehouseOrders = [],
        public array $reroutedOrders = [],
        public int $declinedRequests = 0,
        public int $addresses = 0,
    ) {}

    public static function unchanged(): self
    {
        return new self(false);
    }
}
