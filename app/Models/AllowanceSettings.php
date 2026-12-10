<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A contract's allowance settings: when periods reset, how long they last, and the cover window.
 * A contract without a row uses the defaults (anniversary of the person's start date, 12 months,
 * 60 days). Written only through AllowanceRules::saveSettings().
 *
 * @property int $id
 * @property int $contract_id
 * @property string $reset_basis anniversary|fixed_date
 * @property Carbon|null $anchor_date the first day of a period, for fixed-date resets
 * @property int $period_months
 * @property int $cover_window_days
 */
class AllowanceSettings extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    public const ANNIVERSARY = 'anniversary';

    public const FIXED_DATE = 'fixed_date';

    public const PERIODS = [6, 12, 18, 24, 36];

    protected $table = 'allowance_settings';

    /** @var list<string> */
    protected $fillable = [];

    /** @var array<string, mixed> */
    protected $attributes = [
        'reset_basis' => self::ANNIVERSARY,
        'period_months' => 12,
        'cover_window_days' => 60,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'anchor_date' => 'date',
            'period_months' => 'integer',
            'cover_window_days' => 'integer',
        ];
    }

    /** The current contract's settings, or unsaved defaults. */
    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }
}
