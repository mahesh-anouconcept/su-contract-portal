<?php

namespace App\Models;

use App\ContractEngine\Components\ComponentCatalogue;
use App\Models\Concerns\AuditedWrites;
use Database\Factories\LibraryBlockFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
 * @property string $slug
 * @property string $icon
 * @property string|null $component
 * @property Carbon|null $retired_at
 * @property bool $locked
 * @property int|null $locked_by
 * @property bool $disabled
 * @property bool $optional
 * @property Carbon|null $created_at
 */
class LibraryBlock extends Model implements AuditableContract
{
    use Auditable;
    use AuditedWrites;

    /** @use HasFactory<LibraryBlockFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = ['name', 'slug', 'icon', 'component', 'retired_at'];

    protected static function booted(): void
    {
        static::creating(function (self $block): void {
            if (($block->slug ?? '') === '') {
                $block->slug = self::freeSlug($block->name);
            }
        });
    }

    /** A readable address for a name that no other library component and no ready-made component uses. */
    public static function freeSlug(string $name): string
    {
        $base = Str::limit(Str::slug($name) ?: 'component', 70, '');
        $taken = array_map(fn (string $key): string => str_replace('_', '-', $key), array_keys(ComponentCatalogue::all()));
        $slug = $base;

        for ($n = 2; in_array($slug, $taken, true) || DB::table('library_blocks')->where('slug', $slug)->exists(); $n++) {
            $slug = $base.'-'.$n;
        }

        return $slug;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['retired_at' => 'datetime', 'locked' => 'boolean', 'disabled' => 'boolean', 'optional' => 'boolean'];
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
