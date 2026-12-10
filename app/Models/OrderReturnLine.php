<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Concerns\RefusesDeletion;
use App\Models\Contracts\ContractOwned;
use App\Models\Contracts\MoneyRecord;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * The units of one order line in one return (one row per return and line). At receipt staff record
 * how many arrived and their condition; the accepted units are the ones that earn money or allowance
 * (wearer-damaged units are refused). Never deleted.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $order_return_id
 * @property int $order_line_id
 * @property int $quantity
 * @property int|null $received_quantity
 * @property string|null $condition as_new, faulty or wearer_damaged
 * @property int|null $accepted_quantity
 * @property int $refunded_cents
 */
class OrderReturnLine extends Model implements AuditableContract, ContractOwned, MoneyRecord
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;
    use RefusesDeletion;

    public const AS_NEW = 'as_new';

    public const FAULTY = 'faulty';

    public const WEARER_DAMAGED = 'wearer_damaged';

    /** Condition => label, as shown to staff at receipt. */
    public const CONDITIONS = [
        self::AS_NEW => 'As new',
        self::FAULTY => 'Faulty',
        self::WEARER_DAMAGED => 'Damaged by the wearer',
    ];

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'received_quantity' => 'integer',
            'accepted_quantity' => 'integer',
            'refunded_cents' => 'integer',
        ];
    }
}
