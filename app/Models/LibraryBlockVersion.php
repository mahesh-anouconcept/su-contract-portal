<?php

namespace App\Models;

use App\Models\Concerns\AuditedWrites;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One numbered state of a library block's fields (names, types and Required only: never choices or
 * relations, which belong to a client). Once written it never changes and is never deleted; the
 * database refuses it too. Only App\ContractEngine\BlockLibrary creates one.
 *
 * @property int $id
 * @property int $library_block_id
 * @property int $number
 * @property list<array<string, mixed>> $fields
 * @property int $created_by
 * @property Carbon $created_at
 */
class LibraryBlockVersion extends Model implements AuditableContract
{
    /** @use HasFactory<\Database\Factories\LibraryBlockVersionFactory> */
    use HasFactory;

    use Auditable;
    use AuditedWrites {
        AuditedWrites::save as private saveAudited;
    }

    public const UPDATED_AT = null;

    /** @var list<string> */
    protected $fillable = ['library_block_id', 'number', 'fields', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['number' => 'integer', 'fields' => 'array', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<LibraryBlock, $this> */
    public function block(): BelongsTo
    {
        return $this->belongsTo(LibraryBlock::class, 'library_block_id');
    }

    /** @param  array<string, mixed>  $options */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw new LogicException('A library block version can’t be changed. Save a new version instead.');
        }

        return $this->saveAudited($options);
    }

    public function delete(): never
    {
        throw new LogicException('A library block version can’t be deleted.');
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
