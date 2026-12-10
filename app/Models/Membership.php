<?php

namespace App\Models;

use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A client person's place in a contract: their account (branch or main account) and role.
 * Ownership fields (user, account, role, main admin, restore) are never mass-assigned: only the
 * ClientAccess actions set them.
 *
 * @property int $id
 * @property int $contract_id
 * @property int $user_id
 * @property int $account_id
 * @property int|null $client_role_id
 * @property bool $is_main_admin
 * @property bool $can_restore
 * @property bool $is_recipient a person ordered for who never signs in (App\Auth\Recipients)
 * @property Carbon|null $deactivated_at
 * @property Carbon|null $started_on the start date anniversary allowance periods count from
 * @property string|null $department
 * @property string|null $employment_type
 * @property string|null $job_role
 * @property Carbon|null $address_reminder_sent_at
 * @property bool|null $addresses_exists only when loaded with withExists('addresses')
 */
class Membership extends Model implements AuditableContract, ContractOwned
{
    use Auditable;
    use BelongsToContract;

    /** @use HasFactory<MembershipFactory> */
    use HasFactory;

    protected $table = 'contract_user';

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_main_admin' => 'boolean',
            'can_restore' => 'boolean',
            'is_recipient' => 'boolean',
            'deactivated_at' => 'datetime',
            'started_on' => 'date',
            'address_reminder_sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<ClientRole, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(ClientRole::class, 'client_role_id');
    }

    /** @return HasMany<AllowanceAccount, $this> */
    public function allowanceAccounts(): HasMany
    {
        return $this->hasMany(AllowanceAccount::class);
    }

    /** @return HasMany<PersonAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(PersonAddress::class);
    }

    public function isActive(): bool
    {
        return $this->deactivated_at === null;
    }

    /** The main admin sits above every role. */
    public function level(): int
    {
        return $this->is_main_admin ? ClientRole::MAIN_ADMIN_LEVEL : (int) $this->role?->level;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = (int) ($this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id'));

        return $data;
    }
}
