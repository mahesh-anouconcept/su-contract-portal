<?php

namespace App\ContractEngine;

use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * The contract's internal label (contracts.name): staff only, unique ignoring case and spaces, because one client may hold
 * two contracts. Changing it never changes the slug, and clients never see it (they see the legal name). The refusal never
 * names the other contract. The database index is the final word when two people choose the same label at once.
 */
final class ContractLabel
{
    public const PERMISSION = 'Update:Contract';

    public const MAX = 120;

    public const TAKEN = 'Another contract already uses this label. Choose a different one.';

    public static function clean(string $label): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/\p{Cc}/u', '', $label)));
    }

    /** Does another contract (not this one) already use this label, ignoring case and spaces? */
    public function isTaken(string $label, ?int $except = null): bool
    {
        $label = self::clean($label);
        $same = DB::getDriverName() === 'pgsql'
            ? Contract::query()->where('name', 'ilike', addcslashes($label, '\\%_'))
            : Contract::query()->where('name', $label);

        return $same->when($except !== null, fn ($query) => $query->whereKeyNot($except))->exists();
    }

    /** @throws ContractRulesRefused */
    public function check(string $label, ?int $except = null): string
    {
        $label = self::clean($label);

        if ($label === '' || mb_strlen($label) > self::MAX) {
            throw new ContractRulesRefused('Give the contract an internal label of up to '.self::MAX.' characters.');
        }

        if ($this->isTaken($label, $except)) {
            throw new ContractRulesRefused(self::TAKEN);
        }

        return $label;
    }

    /**
     * Renames the open contract. Update:Contract, an archived contract is refused, the change is audited.
     *
     * @throws ContractRulesRefused
     */
    public function rename(Contract $contract, string $label, Staff $by): Contract
    {
        try {
            return DB::transaction(function () use ($contract, $label, $by): Contract {
                StaffActor::require($by, self::PERMISSION);

                if (app(ContractContext::class)->has() && $contract->getKey() !== app(ContractContext::class)->id()) {
                    throw new ContractRulesRefused('That isn’t the contract that is open.');
                }

                $locked = Contract::query()->whereKey($contract->getKey())->lockForWrite()->firstOrFail();

                if ($locked->status === ContractStatus::Archived) {
                    throw new ContractRulesRefused('This contract is archived, so it can’t be changed.');
                }

                $clean = $this->check($label, $locked->getKey());

                if ($clean !== $locked->name) {
                    $locked->forceFill(['name' => $clean])->save();
                }

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ContractRulesRefused(self::TAKEN);
        }
    }
}
