<?php

namespace App\Auth;

/**
 * The fixed list of permissions a client role can hold. A contract's ceiling and every client
 * role are subsets of it. It never names a catalogue, price or restore permission: clients can't
 * change what Southern Uniforms sells, and restore is a separate, super-admin-granted flag.
 */
final class ClientPermissions
{
    public const ORDER_OWN = 'orders.place-own';

    public const ORDER_FOR_OTHERS = 'orders.place-for-others';

    public const VIEW_ORDERS = 'orders.view-team';

    public const APPROVE_ORDERS = 'orders.approve';

    public const VIEW_PEOPLE = 'people.view';

    public const INVITE_PEOPLE = 'people.invite';

    public const ASSIGN_ROLES = 'people.assign-roles';

    public const DEACTIVATE_PEOPLE = 'people.deactivate';

    public const VIEW_ALLOWANCES = 'allowances.view';

    public const REQUEST_ALLOWANCES = 'allowances.request';

    public const VIEW_REPORTS = 'reports.view';

    public const VIEW_ACTIVITY = 'activity.view';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::ORDER_OWN, self::ORDER_FOR_OTHERS, self::VIEW_ORDERS, self::APPROVE_ORDERS,
            self::VIEW_PEOPLE, self::INVITE_PEOPLE, self::ASSIGN_ROLES, self::DEACTIVATE_PEOPLE,
            self::VIEW_ALLOWANCES, self::REQUEST_ALLOWANCES, self::VIEW_REPORTS, self::VIEW_ACTIVITY,
        ];
    }

    /**
     * Keeps only known permission names, deduplicated and in registry order.
     *
     * @param  iterable<mixed>  $names
     * @return list<string>
     */
    public static function only(iterable $names): array
    {
        $given = collect($names)->filter(fn (mixed $name): bool => is_string($name))->all();

        return array_values(array_intersect(self::all(), $given));
    }
}
