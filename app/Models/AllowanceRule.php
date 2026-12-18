<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Who gets how many of a group each period. Each matching dimension left empty means "any"; the
 * most specific matching rule wins (AllowanceRules). Written only through AllowanceRules.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $allowance_group_id
 * @property string $kind starter|replacement
 * @property string|null $department
 * @property string|null $employment_type
 * @property string|null $job_role
 * @property int|null $account_id
 * @property int $quantity items given (0 in a money group)
 * @property int|null $amount_cents money given, in cents (a money group only)
 */
class AllowanceRule extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    public const STARTER = 'starter';

    public const REPLACEMENT = 'replacement';

    /** The matching dimensions, each nullable ("any"). */
    public const DIMENSIONS = ['department', 'employment_type', 'job_role', 'account_id'];

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['quantity' => 'integer', 'account_id' => 'integer', 'amount_cents' => 'integer'];
    }

    /** @return BelongsTo<AllowanceGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(AllowanceGroup::class, 'allowance_group_id');
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** What the rule gives: cents in a money group, items otherwise. */
    public function amount(): int
    {
        return $this->amount_cents ?? $this->quantity;
    }

    /** How many dimensions the rule sets: more is more specific. */
    public function specificity(): int
    {
        return count(array_filter(self::DIMENSIONS, fn (string $dimension): bool => $this->getAttribute($dimension) !== null));
    }

    public function matches(Membership $person): bool
    {
        foreach (self::DIMENSIONS as $dimension) {
            $value = $this->getAttribute($dimension);

            if ($value !== null && (string) $value !== (string) $person->getAttribute($dimension)) {
                return false;
            }
        }

        return true;
    }

    /** Could one person match both rules? True when no dimension sets two different values. */
    public function overlaps(self $other): bool
    {
        foreach (self::DIMENSIONS as $dimension) {
            $mine = $this->getAttribute($dimension);
            $theirs = $other->getAttribute($dimension);

            if ($mine !== null && $theirs !== null && (string) $mine !== (string) $theirs) {
                return false;
            }
        }

        return true;
    }
}
