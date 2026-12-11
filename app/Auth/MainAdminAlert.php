<?php

namespace App\Auth;

use App\Models\Membership;
use App\Notifications\SystemAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A contract must not run without a main admin. When the main admin is deactivated or leaves, this
 * tells the super admin (after the change commits) if the contract has no active main admin left, so
 * Southern Uniforms can invite a new one from Accounts. The text holds the contract number only,
 * never a name or an email. A failed alert is logged and never stops the change.
 */
final class MainAdminAlert
{
    /** Call inside the transaction that has just deactivated $person. */
    public static function afterDeactivating(Membership $person): void
    {
        if (! $person->is_main_admin) {
            return;
        }

        $contractId = (int) $person->contract_id;

        DB::afterCommit(function () use ($contractId): void {
            $hasOne = DB::table('contract_user')->where('contract_id', $contractId)
                ->where('is_main_admin', true)->whereNull('deactivated_at')->whereNull('deleted_at')->exists();

            if ($hasOne) {
                return;
            }

            Log::warning('Contract has no active main admin', ['contract_id' => $contractId]);

            try {
                SystemAlert::send('A contract has no main admin', [
                    "Contract #{$contractId} has no active main admin.",
                    'Invite a new one: open the contract’s Accounts page and use “Invite main admin”.',
                ]);
            } catch (Throwable $failed) {
                report($failed);
            }
        });
    }
}
