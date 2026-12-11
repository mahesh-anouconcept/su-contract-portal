<?php

namespace App\Models;

use App\Models\Concerns\AuditsOwnContract;
use App\Models\Concerns\BelongsToContract;
use App\Models\Concerns\RefusesDeletion;
use App\Models\Contracts\ContractOwned;
use App\Models\Contracts\MoneyRecord;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One return request for one order (Task 16B-1). It moves requested, then approved or rejected,
 * then received, then completed. Money moves only at completion (App\Returns\ReturnCompletion).
 * Written only by the classes in App\Returns. Never deleted.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $order_id
 * @property int $number the return's number within its order
 * @property string $rma RMA-{order}-{number}
 * @property string $kind change_of_mind or faulty
 * @property string $status requested, approved, rejected, received or completed
 * @property string $reason
 * @property string|null $note
 * @property string $form_token
 * @property string $requested_by_type client or staff
 * @property int $requested_by_id membership id (client) or staff id
 * @property bool $outside_window a faulty return that staff took after the window closed
 * @property int|null $decided_by_staff_id
 * @property CarbonImmutable|null $decided_at
 * @property string|null $decision_note
 * @property int|null $received_by_staff_id
 * @property CarbonImmutable|null $received_at
 * @property int|null $completed_by_staff_id
 * @property CarbonImmutable|null $completed_at
 * @property CarbonImmutable $created_at
 */
class OrderReturn extends Model implements AuditableContract, ContractOwned, MoneyRecord
{
    use Auditable, AuditsOwnContract {
        AuditsOwnContract::transformAudit insteadof Auditable;
    }
    use BelongsToContract;
    use RefusesDeletion;

    public const REQUESTED = 'requested';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const RECEIVED = 'received';

    public const COMPLETED = 'completed';

    public const CHANGE_OF_MIND = 'change_of_mind';

    public const FAULTY = 'faulty';

    /** Statuses whose units are still out: they count against what can be returned. */
    public const OPEN = [self::REQUESTED, self::APPROVED, self::RECEIVED];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'requested', 'outside_window' => false];

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'outside_window' => 'boolean',
            'decided_at' => 'immutable_datetime',
            'received_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<OrderReturnLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(OrderReturnLine::class)->orderBy('id');
    }

    public function kindLabel(): string
    {
        return $this->kind === self::FAULTY ? 'Faulty item' : 'Change of mind';
    }

    public function statusLabel(): string
    {
        return ucfirst($this->status);
    }

    /** The Filament badge colour for this return's status. */
    public function statusColor(): string
    {
        return match ($this->status) {
            self::REQUESTED => 'warning',
            self::APPROVED, self::RECEIVED => 'info',
            self::COMPLETED => 'success',
            self::REJECTED => 'danger',
            default => 'gray',
        };
    }
}
