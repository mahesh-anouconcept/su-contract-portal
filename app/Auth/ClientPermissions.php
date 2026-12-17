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

    public const MANAGE_ADDRESSES = 'people.manage-addresses';

    public const VIEW_ALLOWANCES = 'allowances.view';

    public const REQUEST_ALLOWANCES = 'allowances.request';

    public const VIEW_REPORTS = 'reports.view';

    public const VIEW_ACTIVITY = 'activity.view';

    public const VIEW_INVOICES = 'invoices.view';

    public const REQUEST_RETURNS = 'orders.request-returns';

    /** Plain-language labels, in registry order. */
    public const LABELS = [
        self::ORDER_OWN => 'Order uniforms for themselves',
        self::ORDER_FOR_OTHERS => 'Order for other people',
        self::VIEW_ORDERS => 'See their team’s orders',
        self::APPROVE_ORDERS => 'See their team’s orders waiting for approval',
        self::VIEW_PEOPLE => 'See their team',
        self::INVITE_PEOPLE => 'Invite people and resend invitations',
        self::ASSIGN_ROLES => 'Change people’s roles',
        self::DEACTIVATE_PEOPLE => 'Deactivate and reactivate people',
        self::MANAGE_ADDRESSES => 'Add and change their team’s delivery addresses',
        self::VIEW_ALLOWANCES => 'See their team’s allowances',
        self::REQUEST_ALLOWANCES => 'Request allowance changes',
        self::VIEW_REPORTS => 'See reports',
        self::VIEW_ACTIVITY => 'See their team’s activity',
        self::VIEW_INVOICES => 'See and download the contract’s invoices',
        self::REQUEST_RETURNS => 'Ask to return items on their team’s orders',
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return array_keys(self::LABELS);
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
