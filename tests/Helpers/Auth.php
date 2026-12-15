<?php

use App\Auth\ActingOnBehalf;
use App\Auth\ClientPermissions as P;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\Auth\TermsAcceptance;
use App\Lunar\Models\Order;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\Role;
use App\Models\User;
use App\Support\ContractContext;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Lunar\Admin\Models\Staff;
use PragmaRX\Google2FAQRCode\Google2FA;

/**
 * An activated staff member with app MFA enrolled (unless $mfa is false), holding the given staff
 * roles. The default "Order desk" template has no permissions: panel access and nothing else.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<string>  $roles
 */
function staffMember(array $attributes = [], bool $mfa = true, array $roles = ['Order desk']): Staff
{
    $staff = Staff::factory()->make(['password' => 'correct horse battery staple']);
    $staff->forceFill([
        'activated_at' => now(),
        'admin' => false, // Lunar's factory flags 5% at random; staff:seed-roles upgrades flagged Task 3 admins
        'remember_token' => null, // remember-me is off, so no staff record holds one
        'contracts_limited' => false, // Task 11A: new staff are limited in the database, but most tests want every contract. The limited cases are covered by StaffContractLeakTest (limitedStaff()) and StaffContractAccessTest (real creation path).
        'app_authentication_secret' => $mfa ? app(Google2FA::class)->generateSecretKey(16) : null,
        ...$attributes,
    ])->save();

    if ($roles !== []) {
        app(StaffRoles::class)->seedRoles();
        app(StaffRoles::class)->assignFromConsole($staff, $roles);
    }

    return $staff;
}

/** A TOTP code for the principal's secret, $steps time steps ahead (each step is 30 seconds). */
function totp(HasAppAuthentication $principal, int $steps = 0): string
{
    $google2fa = app(Google2FA::class);

    return $google2fa->oathTotp((string) $principal->getAppAuthenticationSecret(), $google2fa->getTimestamp() + $steps);
}

/** An active super admin with MFA. */
function superAdmin(array $attributes = []): Staff
{
    return staffMember($attributes, roles: ['super_admin']);
}

/**
 * A role holding exactly these permissions, saved through StaffRoles by a separate super admin
 * (who also counts towards the two-super-admin floor).
 *
 * @param  list<string>  $permissions
 */
function roleWith(array $permissions, ?string $name = null): Role
{
    $guard = Auth::guard('staff');
    $previous = $guard->user();
    $admin = signedIn(superAdmin());

    try {
        // Granting act-on-behalf needs a fresh code (a new admin each time, so no code is replayed).
        if (in_array(ActingOnBehalf::PERMISSION, $permissions, true)) {
            expect(app(StepUp::class)->confirm('staff', StaffRoles::STEP_UP_ACT_ON_BEHALF, StaffRoles::NEW_ROLE, totp($admin)))->toBeTrue();
        }

        return app(StaffRoles::class)->saveRole(null, $name ?? 'Role '.Str::random(8), null, $permissions, $admin);
    } finally {
        $previous === null ? $guard->forgetUser() : $guard->setUser($previous);
    }
}

/**
 * Runs $callback with $by signed in on the staff guard only (the person signed in before, if any,
 * comes back afterwards). For actions called directly in flows that are otherwise guest pages.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function asStaff(Staff $by, Closure $callback): mixed
{
    $guard = Auth::guard('staff');
    $previous = $guard->user();
    $guard->setUser($by);

    try {
        return $callback();
    } finally {
        $previous === null ? $guard->forgetUser() : $guard->setUser($previous);
    }
}

/** Signs the staff member in on the staff guard (the role actions act as the signed-in person) and returns them. */
function signedIn(Staff $staff): Staff
{
    test()->actingAs($staff, 'staff');

    return $staff;
}

/** Staff holding one role with exactly these permissions. */
function staffWith(array $permissions, array $attributes = []): Staff
{
    $role = roleWith($permissions);
    $staff = staffMember($attributes, roles: [$role->name]);

    return $staff;
}

/**
 * Confirms a step-up code for $by, who must be signed in on the staff guard. A code works once,
 * so a second confirmation in one test moves the clock on by $steps time steps (30 seconds each).
 */
function stepUp(Staff $by, string $action, int $target, int $steps = 0): void
{
    test()->travel($steps * 30)->seconds();
    expect(app(StepUp::class)->confirm('staff', $action, $target, totp($by)))->toBeTrue();
}

/** The role names a staff member holds, read from the database. */
function rolesOf(Staff $staff): array
{
    return Staff::query()->findOrFail($staff->id)->roles()->pluck('name')->sort()->values()->all();
}

/**
 * Contract with a main account and two branches. Roles: Branch admin (50) and User (10).
 * People: main admin, a branch admin and a user in each branch.
 *
 * The ceiling is published as version 1 (clients hold nothing without a live version). Pass
 * `published: false` for a test that publishes its own versions; the world then has none.
 *
 * @return array<string, mixed>
 */
function clientWorld(?array $ceiling = null, bool $published = true, ?string $clientName = null): array
{
    $contract = Contract::factory()->create($clientName === null ? [] : ['client_name' => $clientName]);
    app(ContractContext::class)->set($contract);

    $main = Account::factory()->create(['name' => 'Head office']);
    $east = Account::factory()->create(['name' => 'East', 'parent_id' => $main->id]);
    $west = Account::factory()->create(['name' => 'West', 'parent_id' => $main->id]);
    $branchAdmin = ClientRole::factory()->create(['name' => 'Branch admin', 'level' => 50, 'permissions' => [
        P::ORDER_OWN, P::VIEW_PEOPLE, P::INVITE_PEOPLE, P::ASSIGN_ROLES, P::DEACTIVATE_PEOPLE, P::APPROVE_ORDERS,
    ]]);
    $user = ClientRole::factory()->create(['name' => 'User', 'level' => 10, 'permissions' => [P::ORDER_OWN]]);

    $world = [
        'contract' => $contract, 'main' => $main, 'east' => $east, 'west' => $west,
        'branchAdminRole' => $branchAdmin, 'userRole' => $user,
        'owner' => clientMember($main, null, mainAdmin: true),
        'eastAdmin' => clientMember($east, $branchAdmin),
        'eastUser' => clientMember($east, $user),
        'westAdmin' => clientMember($west, $branchAdmin),
        'westUser' => clientMember($west, $user),
    ];

    if ($published) {
        // The first publish needs a main admin and a product (G2), so the people come first.
        setCeiling($contract, $ceiling ?? P::all());
        // Publishing saves the contract again (client name, updated_at), so the instance above is stale.
        $contract->refresh();
        $world['contract'] = $contract;
    }

    return $world;
}

/** An activated client person with MFA, in the current contract. */
function clientMember(Account $account, ?ClientRole $role, bool $mainAdmin = false): Membership
{
    $user = User::factory()->create();
    $user->forceFill(['activated_at' => now(), 'app_authentication_secret' => 'JBSWY3DPEHPK3PXP', 'terms_accepted_at' => now(), 'terms_version' => TermsAcceptance::VERSION])->save();

    $membership = new Membership;
    $membership->forceFill([
        'user_id' => $user->id, 'account_id' => $account->id,
        'client_role_id' => $role?->id, 'is_main_admin' => $mainAdmin,
    ])->save();

    return $membership->fresh();
}

function actAs(Membership $membership): Membership
{
    test()->actingAs(User::query()->findOrFail($membership->user_id), 'web');

    return $membership;
}

/** Lets the roles in $roles order for others, see team orders and allowances and read reports. */
function grantClientPermissions(ClientRole $role, array $permissions): void
{
    $role->forceFill(['permissions' => array_values(array_unique([...$role->permissions, ...$permissions]))])->save();
}
