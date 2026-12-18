<?php

namespace App\Auth;

use App\Allowances\Allowances;
use App\ContractEngine\AccountLock;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\StructureLimits;
use App\Models\Account;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\User;
use App\Orders\OrderRefused;
use App\Orders\WhoMayOrder;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lunar\Admin\Models\Staff;

/**
 * A recipient is a person someone orders for who never signs in (a sub-agent's customer or
 * staff member). They are a normal membership with a name only: no real email, never activated,
 * no invitation, so they appear in the order screens and carry their own allowance, address and
 * approvals like anyone else. Only a person holding `orders.place-for-others` adds one, only
 * inside their own part of the organisation, and only under a sub-agent account (or under any of their accounts when only managers
 * sign in: "Who signs in and orders?" is only managers, StructureLimits::managersOnly). Southern Uniforms staff add them too, but only to a managers-only contract. The recipient
 * gets the lowest role the person may give, so the person sees them (see down, never sideways)
 * and no peer sub-agent does.
 */
final class Recipients
{
    public const MAX_NAME = 100;

    public function __construct(
        private readonly ClientAccess $access,
        private readonly Allowances $allowances,
        private readonly ContractVersions $versions,
        private readonly WhoMayOrder $whoMayOrder,
        private readonly ClientInvitations $invitations,
        private readonly ContractContext $context,
    ) {}

    /**
     * @throws ClientAccessRefused with a reason the person can read
     */
    public function add(string $name, int $accountId, Membership $by): Membership
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        if (mb_strlen($name) < 2 || mb_strlen($name) > self::MAX_NAME) {
            throw new ClientAccessRefused('Enter the recipient’s name (2 to 100 characters).');
        }

        return DB::transaction(function () use ($name, $accountId, $by): Membership {
            $actor = $this->access->actor($by, permission: ClientPermissions::ORDER_FOR_OTHERS);

            // Recipients exist only to be ordered for: the contract must let admins order for others.
            try {
                $this->whoMayOrder->assertBlockAllows($this->versions->live() ?? throw new OrderRefused('Your contract isn’t ready for orders yet.'), forOthers: true);
            } catch (OrderRefused $refused) {
                throw new ClientAccessRefused($refused->getMessage());
            }

            // Contract row, then account row (AccountLock): an account deactivated in flight finishes first. With managers only, staff
            // have no login anywhere, so a manager adds them under any account of their own part; otherwise only under a sub-agent.
            $managersOnly = app(StructureLimits::class)->managersOnly();

            if (! in_array($accountId, $this->access->subtreeOf($actor), true) || ! AccountLock::exists($accountId) || ! ($managersOnly || $this->isUnderSubAgent($accountId))) {
                throw new ClientAccessRefused($managersOnly ? 'Choose one of your own accounts.' : 'Recipients can only be added under one of your sub-agent accounts.');
            }

            $role = $this->access->assignableRoles($actor)->sortBy('level')->first()
                ?? throw new ClientAccessRefused('There is no role below yours to give a recipient. Ask your main admin.');

            return $this->create($name, $accountId, (int) $role->getKey());
        });
    }

    /**
     * Southern Uniforms staff add a person with no login to a contract whose staff have none ("Who signs in and orders?": only managers, as the version in
     * force says, or the draft before the first one). Like a recipient: a name only, never invited, ordered for by a manager who sees them.
     * Needs the same staff permission as inviting people, for a contract the staff member may see.
     *
     * @throws ClientAccessRefused with a reason the person can read
     */
    public function addByStaff(Contract $contract, string $name, int $accountId, int $roleId, Staff $by): Membership
    {
        $name = self::cleanName($name);

        return $this->context->run($contract, fn (): Membership => DB::transaction(function () use ($contract, $name, $accountId, $roleId, $by): Membership {
            $this->invitations->staffWhoMayInvite($by, $contract);
            Contract::query()->whereKey($contract->getKey())->lockForWrite()->firstOrFail();

            if (! app(StructureLimits::class)->managersOnly()) {
                throw new ClientAccessRefused('Everyone in this contract signs in, so invite this person instead. To add people without a sign-in, choose “Only managers, for their staff” in People and places.');
            }

            if (! AccountLock::exists($accountId)) {
                throw new ClientAccessRefused('Choose one of this contract’s accounts.');
            }

            $role = ClientRole::query()->whereKey($roleId)->where('level', '<', ClientRole::MAIN_ADMIN_LEVEL)->first()
                ?? throw new ClientAccessRefused('Choose one of this contract’s roles.');

            return $this->create($name, $accountId, (int) $role->getKey());
        }));
    }

    /**
     * @throws ClientAccessRefused
     */
    private static function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) preg_replace('/\p{Cc}/u', '', $name)) ?? '');

        if (mb_strlen($name) < 2 || mb_strlen($name) > self::MAX_NAME) {
            throw new ClientAccessRefused('Enter the person’s name (2 to 100 characters).');
        }

        if (preg_match('/^[=+\-@]/', $name) === 1) {
            throw new ClientAccessRefused('The name can’t start with = + - or @.');
        }

        return $name;
    }

    /** The person: a user with a name only (an address that can never receive mail, a random password nobody knows) and their place. */
    private function create(string $name, int $accountId, int $roleId): Membership
    {
        $user = new User;
        $user->forceFill([
            'name' => $name,
            'email' => 'recipient-'.Str::uuid().'@recipients.invalid',
            'password' => bin2hex(random_bytes(32)),
        ])->save();

        $membership = new Membership;
        $membership->forceFill([
            'user_id' => $user->getKey(), 'account_id' => $accountId, 'client_role_id' => $roleId, 'is_recipient' => true,
        ])->save();
        $this->allowances->start($membership);

        return $membership;
    }

    /** The account, or one above it, is a sub-agent. */
    private function isUnderSubAgent(int $accountId): bool
    {
        $accounts = Account::query()->get(['id', 'parent_id', 'is_sub_agent'])->keyBy('id');
        $seen = [];

        for ($account = $accounts->get($accountId); $account !== null && ! in_array($account->id, $seen, true); $account = $accounts->get($account->parent_id)) {
            if ($account->is_sub_agent) {
                return true;
            }

            $seen[] = $account->id;
        }

        return false;
    }
}
