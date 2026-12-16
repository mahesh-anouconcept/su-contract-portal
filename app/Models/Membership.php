<?php

namespace App\Models;

use App\Auth\ActingOnBehalf;
use App\Auth\ClientAccess;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use App\Restore\Recoverable;
use App\Restore\RecycleBinRecord;
use App\Restore\RestoreRefused;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
 * @property Carbon|null $left_on the Sydney date the person left (Task 11C); set only on a deactivated person
 * @property string|null $left_by_type client|staff
 * @property Carbon|null $personal_data_removed_at when the name and email were de-identified
 * @property Carbon|null $started_on the start date anniversary allowance periods count from
 * @property string|null $department
 * @property string|null $employment_type
 * @property string|null $job_role
 * @property array<string, mixed>|null $field_values the values of the Staff details fields people added: field key => value (App\People\PersonFieldValues)
 * @property Carbon|null $address_reminder_sent_at
 * @property bool|null $addresses_exists only when loaded with withExists('addresses')
 */
class Membership extends Model implements AuditableContract, ContractOwned, Recoverable
{
    use Auditable;
    use BelongsToContract;

    /** @use HasFactory<MembershipFactory> */
    use HasFactory;

    use RecycleBinRecord;

    protected $table = 'contract_user';

    protected static function booted(): void
    {
        // Roles and permissions are not changed on a person's behalf (R7).
        static::deleting(fn () => ActingOnBehalf::refuseWhileActing('Deleting a person'));
        static::saving(function (Membership $person): void {
            if ($person->exists && $person->isDirty(['client_role_id', 'is_main_admin', 'can_restore', 'account_id'])) {
                ActingOnBehalf::refuseWhileActing('Changing roles, permissions or branches');
            }
        });
    }

    /** @var list<string> */
    protected $fillable = ['field_values'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_main_admin' => 'boolean',
            'can_restore' => 'boolean',
            'is_recipient' => 'boolean',
            'deactivated_at' => 'datetime',
            'left_on' => 'date',
            'personal_data_removed_at' => 'datetime',
            'started_on' => 'date',
            'field_values' => 'array',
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

    public static function recycleTypeLabel(): string
    {
        return 'Person';
    }

    public function recycleLabel(): string
    {
        $user = $this->user;

        return $user === null ? "Person #{$this->id}" : (string) $user->getAttribute('name');
    }

    public static function clientMayRestore(): bool
    {
        return true;
    }

    /** @return list<Model|null> */
    public function restoreParents(): array
    {
        return [
            $this->account()->withTrashed()->first(),
            $this->client_role_id === null ? null : $this->role()->withTrashed()->first(),
        ];
    }

    /**
     * A person comes back deactivated, with a role that is still allowed. A client restorer may
     * only bring back people below their own level, and never a main admin.
     */
    public function checkRestore(?Membership $by): void
    {
        // One live place per person, across contracts: a plain existence check, no other contract's data is read.
        if (DB::table($this->getTable())->where('user_id', $this->user_id)->whereNull('deleted_at')->where('id', '!=', $this->getKey())->exists()) {
            throw new RestoreRefused('This person already has a live place in a contract, so restoring this one would clash.');
        }

        if ($this->left_on !== null) {
            throw new RestoreRefused('This person has left. Restoring them would bring back a leaver.');
        }

        if ($by !== null && $this->is_main_admin) {
            throw new RestoreRefused('Only Southern Uniforms staff can restore a main admin.');
        }

        if ($this->is_main_admin) {
            return;
        }

        $role = $this->role;

        if ($role === null || array_diff($role->permissions, app(ClientAccess::class)->ceiling()) !== []) {
            throw new RestoreRefused('This person’s role holds permissions the contract no longer allows. Fix the role first.');
        }

        if ($by !== null && $role->level >= $by->level()) {
            throw new RestoreRefused('You can only restore people below your own level.');
        }
    }

    /** Back deactivated, with the restore flag cleared: a person restored never gets access back by themselves. */
    public function prepareRestore(): void
    {
        $this->forceFill(['deactivated_at' => $this->deactivated_at ?? now(), 'can_restore' => false]);
    }

    /** Invitations that were open when the person was deleted come back revoked. */
    public function afterRestore(): void
    {
        UserInvitation::query()->active()->where('membership_id', $this->getKey())->get()
            ->each(fn (UserInvitation $invitation) => $invitation->forceFill(['revoked_at' => now()])->save());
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
