<?php

namespace App\Auth;

use App\Models\Contract;
use App\Models\StaffContractAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;

/**
 * Which contracts may a staff member see? The one answer for every staff screen, picker, reader and
 * action (Task 11A). A role says what a person may do; this says where.
 *
 * - An active super admin sees every contract.
 * - A person the super admin set to "all contracts" (`contracts_limited` is explicitly false) sees every contract.
 * - Everyone else is limited (the default; a null or missing flag counts as limited) and sees only the contracts in `staff_contract_access`.
 *   A limited person with no rows sees nothing.
 * - Nobody signed in, or inactive, sees nothing.
 *
 * Staff screens never call `Contract::query()` themselves (an architecture test enforces it): they
 * use query() here, so an unknown or hidden contract is simply not found.
 */
final class StaffContracts
{
    /** The staff member signed in on the staff guard, if any. */
    public static function signedIn(): ?Staff
    {
        $user = Auth::guard(StaffRoles::GUARD)->user();

        return $user instanceof Staff ? $user : null;
    }

    /** Does this person see every contract? */
    public static function seesAll(?Staff $staff): bool
    {
        return $staff !== null
            && PanelAccess::isActiveStaff($staff)
            && (PanelAccess::isActiveSuperAdmin($staff) || self::isExplicitlyUnlimited($staff));
    }

    /** Unlimited only when the flag is explicitly false or 0. A null or missing flag means limited. */
    private static function isExplicitlyUnlimited(Staff $staff): bool
    {
        $flag = $staff->getAttribute('contracts_limited');

        return $flag !== null && ! (bool) $flag;
    }

    /**
     * The contract ids a limited person may see, or null when they see all of them.
     *
     * @return list<int>|null
     */
    public static function ids(?Staff $staff): ?array
    {
        if (self::seesAll($staff)) {
            return null;
        }

        if ($staff === null || ! PanelAccess::isActiveStaff($staff)) {
            return [];
        }

        return StaffContractAccess::query()->where('staff_id', $staff->getKey())->pluck('contract_id')->map(fn (mixed $id): int => (int) $id)->all();
    }

    /**
     * The contracts the person may see, as a query. Defaults to the staff member signed in.
     *
     * @return Builder<Contract>
     */
    public static function query(?Staff $staff = null): Builder
    {
        $staff ??= self::signedIn();
        $ids = self::ids($staff);

        return $ids === null ? Contract::query() : Contract::query()->whereKey($ids);
    }

    public static function allows(?Staff $staff, int $contractId): bool
    {
        $ids = self::ids($staff);

        return $ids === null ? $staff !== null : in_array($contractId, $ids, true);
    }

    /**
     * Staff to tell about something in a contract (for example an order waiting for Southern Uniforms
     * approval): active, with MFA, holding the permission, and allowed to see that contract. Anyone
     * else never hears about it. (The approval email sender, when it is built, asks here.)
     *
     * @return Collection<int, Staff>
     */
    public static function recipientsFor(int $contractId, string $permission): Collection
    {
        $roles = app(StaffRoles::class);

        return Staff::query()->whereNotNull('activated_at')->whereNull('deactivated_at')->orderBy('id')->get()
            ->filter(fn (Staff $staff): bool => PanelAccess::isActiveStaffWithMfa($staff)
                && $roles->permissionsOf($staff)->contains($permission)
                && self::allows($staff, $contractId))
            ->values();
    }

    /** The contract, or null when it doesn't exist or the signed-in person may not see it. */
    public static function find(mixed $id): ?Contract
    {
        return is_numeric($id) ? self::query()->find((int) $id) : null;
    }

    /** The contract with this readable key (slug), or null when it doesn't exist or the signed-in person may not see it. */
    public static function findBySlug(mixed $slug): ?Contract
    {
        return is_string($slug) && $slug !== '' ? self::query()->where('slug', $slug)->first() : null;
    }

    /**
     * Slugs of the contracts the signed-in person may see, keyed by contract id (for links to many contracts' pages).
     *
     * @return array<int, string>
     */
    public static function slugs(): array
    {
        return self::query()->pluck('slug', 'id')->all();
    }
}
