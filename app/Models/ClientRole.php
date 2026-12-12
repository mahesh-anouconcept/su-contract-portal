<?php

namespace App\Models;

use App\Auth\ActingOnBehalf;
use App\Models\Concerns\BelongsToContract;
use App\Models\Contracts\ContractOwned;
use App\Restore\Recoverable;
use App\Restore\RecycleBinRecord;
use App\Restore\RestoreRefused;
use Database\Factories\ClientRoleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A role inside one contract (a branch admin, a user, or one the main admin built). Its
 * permissions only take effect within the contract's ceiling, checked each time they are used.
 *
 * @property int $id
 * @property int $contract_id
 * @property string $name
 * @property int $level
 * @property list<string> $permissions
 */
class ClientRole extends Model implements AuditableContract, ContractOwned, Recoverable
{
    use Auditable;
    use BelongsToContract;

    /** @use HasFactory<ClientRoleFactory> */
    use HasFactory;

    use RecycleBinRecord;

    /** The main admin's level: above every role, which ranges 1-99. */
    public const MAIN_ADMIN_LEVEL = 100;

    /** @var list<string> */
    protected $fillable = ['name', 'level', 'permissions'];

    protected static function booted(): void
    {
        // Roles and permissions are not changed on a person's behalf (R7).
        foreach (['saving', 'deleting'] as $event) {
            static::registerModelEvent($event, fn () => ActingOnBehalf::refuseWhileActing('Changing or deleting roles and permissions'));
        }
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'permissions' => 'array',
        ];
    }

    public static function recycleTypeLabel(): string
    {
        return 'Role';
    }

    public function recycleLabel(): string
    {
        return $this->name;
    }

    public static function clientMayRestore(): bool
    {
        return true;
    }

    /** Name only: the level and permissions decide access, so a rebuild never changes them. */
    public static function rebuildable(): array
    {
        return ['name'];
    }

    /** @return array<string, list<mixed>> */
    public static function rebuildRules(): array
    {
        return ['name' => ['required', 'string', 'max:60']];
    }

    /** A live role with the same name (any case) refuses a restore or a rebuild. */
    public function checkRestore(?Membership $by): void
    {
        $this->assertNameFree($this->name);
    }

    /** @param  array<string, mixed>  $values */
    public function checkRebuild(array $values): void
    {
        if (isset($values['name'])) {
            $this->assertNameFree((string) $values['name']);
        }
    }

    private function assertNameFree(string $name): void
    {
        $taken = static::query()->whereKeyNot($this->getKey())->pluck('name')
            ->contains(fn (string $other): bool => mb_strtolower($other) === mb_strtolower($name));

        if ($taken) {
            throw new RestoreRefused('A live role already has the name “'.$name.'”. That would clash. Rename or remove it first.');
        }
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
