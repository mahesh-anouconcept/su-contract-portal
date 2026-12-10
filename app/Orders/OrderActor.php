<?php

namespace App\Orders;

use App\Models\Membership;
use Lunar\Admin\Models\Staff;

/**
 * Who made an order change, for the state log: a staff member, a client person, or the system
 * (a scheduled job or a payment event, named by a short label). Staff and client actors are
 * authorised by the service that receives them; a system actor is only ever built in code.
 */
final readonly class OrderActor
{
    public const STAFF = 'staff';

    public const CLIENT = 'client';

    public const SYSTEM = 'system';

    private function __construct(public string $type, public ?int $id, public ?string $label) {}

    public static function staff(Staff $staff): self
    {
        return new self(self::STAFF, (int) $staff->getKey(), null);
    }

    public static function client(Membership $person): self
    {
        return new self(self::CLIENT, (int) $person->getKey(), null);
    }

    public static function system(string $label): self
    {
        return new self(self::SYSTEM, null, mb_substr($label, 0, 60));
    }
}
