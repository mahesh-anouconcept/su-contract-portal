<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use LogicException;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One add-only line in an allowance ledger. Entries are never changed or removed: the database
 * refuses it, and so does this model. A mistake is corrected with another entry.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $allowance_account_id
 * @property string $type
 * @property int $quantity signed: + gives units, - takes them
 * @property string|null $source
 * @property int|null $reverses_entry_id
 * @property int|null $order_line_id
 * @property int|null $unit_no
 * @property Carbon $period_start
 * @property Carbon $effective_on
 * @property Carbon|null $effective_until
 * @property string|null $reason
 * @property string|null $requested_by
 * @property int|null $adjustment_request_id
 * @property int|null $contract_version
 * @property int|null $actor_staff_id
 * @property int|null $actor_membership_id
 * @property Carbon $created_at
 */
class AllowanceEntry extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    public const GRANT = 'grant';

    public const EXPIRE = 'expire';

    public const ADJUST = 'adjust';

    public const RESERVE = 'reserve';

    public const RELEASE = 'release';

    public const RETURN = 'return';

    public const COVER = 'cover';

    public const SOURCE_START = 'start';

    public const SOURCE_RESET = 'reset';

    public const SOURCE_ADJUST_END = 'adjust_end';

    public const SOURCE_RELEASE_AFTER_RESET = 'release_after_reset';

    /** Plain-language labels for the ledger screens. */
    public const LABELS = [
        self::GRANT => 'Granted',
        self::EXPIRE => 'Expired',
        self::ADJUST => 'Adjusted',
        self::RESERVE => 'Ordered',
        self::RELEASE => 'Released',
        self::RETURN => 'Returned',
        self::COVER => 'Covered a paid item',
    ];

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'period_start' => 'date',
            'effective_on' => 'date',
            'effective_until' => 'date',
        ];
    }

    /** @return BelongsTo<AllowanceAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AllowanceAccount::class, 'allowance_account_id');
    }

    /**
     * The expiry posted when this adjustment ended.
     *
     * @return HasOne<AllowanceEntry, $this>
     */
    public function expiry(): HasOne
    {
        return $this->hasOne(self::class, 'reverses_entry_id')->where('type', self::EXPIRE);
    }

    /** Entries are add-only: every update or delete is refused. */
    protected function guardWrite(): void
    {
        throw new LogicException('Allowance entries are add-only.');
    }
}
