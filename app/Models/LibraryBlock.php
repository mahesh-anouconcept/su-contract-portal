<?php

namespace App\Models;

use App\Models\Concerns\AuditedWrites;
use Database\Factories\LibraryBlockFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * A saved block in the global block library: a name, an icon and numbered versions of its fields.
 * Global (no contract), staff-only. Written only by App\ContractEngine\BlockLibrary. It is retired,
 * never deleted. Every change is audited.
 *
 * @property int $id
 * @property string $name
 * @property string $icon
 * @property string|null $component
 * @property Carbon|null $retired_at
 */
class LibraryBlock extends Model implements AuditableContract
{
    use Auditable;

    use AuditedWrites;
    /** @use HasFactory<LibraryBlockFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['name', 'icon', 'component', 'retired_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['retired_at' => 'datetime'];
    }

    /** @return HasMany<LibraryBlockVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(LibraryBlockVersion::class)->orderBy('number');
    }

    /** A library block is retired, never deleted. */
    public function delete(): never
    {
        throw new LogicException('A library block can’t be deleted. Retire it instead.');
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
