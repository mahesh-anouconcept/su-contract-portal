<?php

namespace App\Models;

use App\Models\Concerns\AuditedWrites;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Lunar\Admin\Models\Staff;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A saved starting point: a copy of one contract's setup (its parts, Structure layout, products with their prices and allowance rules) and
 * nothing of its client. Global, staff-only. Written only by App\ContractEngine\Starts\ContractTemplates. Soft deleted, so it can be restored.
 * Every change is audited; the audit rows carry no contract.
 *
 * @property int $id
 * @property string $name
 * @property int|null $source_contract_id
 * @property string $source_contract_name The contract's name when the template was saved
 * @property int $created_by
 * @property array<string, mixed> $setup
 * @property Carbon $created_at
 * @property Carbon|null $deleted_at
 */
class ContractTemplate extends Model implements AuditableContract
{
    use Auditable;
    use AuditedWrites;
    use SoftDeletes;

    /** @var list<string> */
    protected $fillable = ['name'];

    /**
     * The setup is big and holds prices: the audit row keeps the name, who made it and where from, not the copy itself.
     *
     * @var list<string>
     */
    protected $auditExclude = ['setup'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['setup' => 'array'];
    }

    /** @return BelongsTo<Staff, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'created_by');
    }

    /**
     * Global: audit rows carry no contract.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = null;

        return $data;
    }
}
