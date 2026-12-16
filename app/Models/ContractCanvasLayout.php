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
 * Where each card sits on a contract's Blueprint canvas: one row per contract. Written only by
 * App\ContractEngine\CanvasLayout. It is not part of a contract version: moving a card never
 * changes what the contract does. Every change is audited.
 *
 * @property int $id
 * @property int $contract_id
 * @property array<string, array{x: int, y: int}> $cards
 * @property Carbon $updated_at
 */
class ContractCanvasLayout extends Model implements AuditableContract, ContractOwned
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['cards' => 'array'];
    }
}
