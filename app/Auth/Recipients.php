<?php

namespace App\Auth;

use App\Allowances\Allowances;
use App\ContractEngine\AccountLock;
use App\ContractEngine\ContractVersions;
use App\Models\Account;
use App\Models\Membership;
use App\Models\User;
use App\Orders\OrderRefused;
use App\Orders\WhoMayOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A recipient is a person someone orders for who never signs in (a sub-agent's customer or
 * staff member). They are a normal membership with a name only: no real email, never activated,
 * no invitation, so they appear in the order screens and carry their own allowance, address and
 * approvals like anyone else. Only a person holding `orders.place-for-others` adds one, only
 * inside their own part of the organisation, and only under a sub-agent account. The recipient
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

            // Contract row, then account row (AccountLock): an account deactivated in flight finishes first.
            if (! in_array($accountId, $this->access->subtreeOf($actor), true) || ! AccountLock::exists($accountId) || ! $this->isUnderSubAgent($accountId)) {
                throw new ClientAccessRefused('Recipients can only be added under one of your sub-agent accounts.');
            }

            $role = $this->access->assignableRoles($actor)->sortBy('level')->first()
                ?? throw new ClientAccessRefused('There is no role below yours to give a recipient. Ask your main admin.');

            $user = new User;
            $user->forceFill([
                'name' => $name,
                'email' => 'recipient-'.Str::uuid().'@recipients.invalid',
                'password' => bin2hex(random_bytes(32)),
            ])->save();

            $membership = new Membership;
            $membership->forceFill([
                'user_id' => $user->getKey(), 'account_id' => $accountId, 'client_role_id' => $role->getKey(), 'is_recipient' => true,
            ])->save();
            $this->allowances->start($membership);

            return $membership;
        });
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
