<?php

namespace App\Models;

use App\Enums\AustralianState;
use App\Enums\WhoOrders;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use App\Restore\Recoverable;
use App\Restore\RecycleBinRecord;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * An account under a contract (a site, branch, sub-agent or head office).
 *
 * @property int $id
 * @property int $contract_id
 * @property string $name
 * @property WhoOrders $who_orders
 * @property int|null $parent_id
 * @property bool $is_sub_agent
 * @property AustralianState|null $address_state
 * @property string|null $address_recipient
 * @property string|null $address_line_one
 * @property string|null $address_line_two
 * @property string|null $address_suburb
 * @property string|null $address_postcode
 * @property string|null $address_phone
 * @property string|null $address_instructions
 */
class Account extends Model implements AuditableContract, ContractOwned, Recoverable
{
    use Auditable;
    use BelongsToContract;

    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    use RecycleBinRecord;

    /** @var list<string> */
    protected $fillable = ['name', 'who_orders', 'parent_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'who_orders' => WhoOrders::class,
            'is_sub_agent' => 'boolean',
            'address_state' => AustralianState::class,
        ];
    }

    /** The delivery address columns, never mass-assigned: App\ContractEngine\AccountAddresses writes them. */
    public const ADDRESS_FIELDS = [
        'address_recipient', 'address_line_one', 'address_line_two', 'address_suburb',
        'address_state', 'address_postcode', 'address_phone', 'address_instructions',
    ];

    public function hasAddress(): bool
    {
        return $this->address_line_one !== null;
    }

    public static function recycleTypeLabel(): string
    {
        return 'Account';
    }

    public function recycleLabel(): string
    {
        return $this->name;
    }

    public static function clientMayRestore(): bool
    {
        return true;
    }

    /** @return list<string> */
    public static function rebuildable(): array
    {
        return ['name'];
    }

    /** @return array<string, list<mixed>> */
    public static function rebuildRules(): array
    {
        return ['name' => ['required', 'string', 'max:255']];
    }

    /** @return list<Model|null> */
    public function restoreParents(): array
    {
        return [$this->parent_id === null ? null : $this->parent()->withTrashed()->first()];
    }

    /** @return BelongsTo<Account, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'parent_id');
    }

    /** @return HasMany<Account, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Account::class, 'parent_id');
    }

    /**
     * Audit rows take the contract from the record itself, never from the request.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = (int) ($this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id'));

        return $data;
    }
}
