<?php

namespace App\Models\Concerns;

use App\Exceptions\StaleRecord;
use App\Models\Relations\GuardedBelongsTo;
use App\Models\Relations\GuardedHasMany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Events\NullDispatcher;
use LogicException;

/**
 * Every write of an audited model runs in one transaction with its audit row, and is refused if
 * the row changed since it was loaded (so audit "old values" are always the real ones).
 * Writes that skip model events would skip ownership checks and auditing, so they are refused,
 * including createQuietly() and withoutEvents(), which still pass through save().
 */
trait AuditedWrites
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        $this->assertAuditable();

        return $this->getConnection()->transaction(function () use ($options): bool {
            if (! $this->exists) {
                $this->guardCreate();
            } elseif ($this->isDirty()) {
                $this->guardWrite();
                $this->assertNotStale(array_keys($this->getDirty()));
            }

            return parent::save($options);
        });
    }

    public function delete(): ?bool
    {
        $this->assertAuditable();

        if ($this->isDirty()) {
            // The delete audit records the in-memory values, so unsaved edits would forge the before-image.
            throw new LogicException('Save or discard changes to '.static::class.' before deleting it.');
        }

        return $this->getConnection()->transaction(function (): ?bool {
            if ($this->exists) {
                $this->guardWrite();
                // The delete audit records the in-memory values: they must be the row's real values,
                // and all of them, even if the record was loaded with only some columns.
                $row = $this->lockedCurrentRow(array_keys($this->getRawOriginal()), forDelete: ! in_array(SoftDeletes::class, class_uses_recursive($this), true));
                $this->setRawAttributes($row->getRawOriginal(), true);
            }

            return parent::delete();
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function incrementOrDecrement($column, $amount, $extra, $method): mixed
    {
        $this->assertAuditable();

        return $this->getConnection()->transaction(fn (): mixed => parent::incrementOrDecrement($column, $amount, $extra, $method));
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    protected function incrementOrDecrementEach(array $columns, array $extra, string $method): mixed
    {
        $this->assertAuditable();

        return $this->getConnection()->transaction(fn (): mixed => parent::incrementOrDecrementEach($columns, $extra, $method));
    }

    /**
     * saveOrIgnore() inserts without going through save(), so it is refused outright.
     *
     * @param  array<string, mixed>  $options
     * @param  array<int, string>|string|null  $uniqueBy
     */
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): never
    {
        $this->refuseQuietWrite();
    }

    /**
     * Relationships of audited models refuse touch() and rawUpdate(), which skip events.
     *
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  TDeclaringModel  $parent
     * @param  string  $foreignKey
     * @param  string  $localKey
     * @return GuardedHasMany<TRelatedModel, TDeclaringModel>
     */
    protected function newHasMany(Builder $query, Model $parent, $foreignKey, $localKey)
    {
        return new GuardedHasMany($query, $parent, $foreignKey, $localKey);
    }

    /**
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  TDeclaringModel  $child
     * @param  string  $foreignKey
     * @param  string  $ownerKey
     * @param  string  $relation
     * @return GuardedBelongsTo<TRelatedModel, TDeclaringModel>
     */
    protected function newBelongsTo(Builder $query, Model $child, $foreignKey, $ownerKey, $relation)
    {
        return new GuardedBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }

    /** Checks before creating a record. Models that need more (contract ownership) override it. */
    protected function guardCreate(): void {}

    /** Checks before any write to an existing record. Models that need more (ownership) override it. */
    protected function guardWrite(): void {}

    /**
     * Refuses writes whose audit would be skipped or could commit separately from the write.
     */
    private function assertAuditable(): void
    {
        $dispatcher = static::getEventDispatcher();

        if ($dispatcher === null || $dispatcher instanceof NullDispatcher) {
            $this->refuseQuietWrite();
        }

        $default = config('database.default');
        $auditConnection = config('audit.drivers.database.connection') ?? $default;

        if (($this->getConnectionName() ?? $default) !== $auditConnection) {
            throw new LogicException(static::class.' must use the audit connection, so the write and its audit commit together.');
        }
    }

    private function refuseQuietWrite(): never
    {
        throw new LogicException(static::class.' is audited: writes that skip model events are not allowed.');
    }

    /**
     * @param  list<string>  $columns
     */
    private function assertNotStale(array $columns): void
    {
        $this->lockedCurrentRow($columns);
    }

    /**
     * Locks the row, checks the given columns still hold the values this instance loaded, and
     * returns the whole current row.
     *
     * @param  list<string>  $columns
     */
    private function lockedCurrentRow(array $columns, bool $forDelete = false): Model
    {
        // A restore writes a row that is in the recycle bin, and a repeat delete finds a deleted one:
        // only the soft-delete filter is lifted, the contract scope stays.
        $query = in_array(SoftDeletes::class, class_uses_recursive($this), true)
            ? $this->newQueryWithoutScope(SoftDeletingScope::class)
            : $this->newQuery();

        $query->whereKey($this->getKey());
        $current = ($forDelete ? $query->lockForDelete() : $query->lockForWrite())->first();

        if ($current === null) {
            throw new StaleRecord;
        }

        foreach ($columns as $column) {
            if ((string) $current->getRawOriginal($column) !== (string) $this->getRawOriginal($column)) {
                throw new StaleRecord;
            }
        }

        return $current;
    }
}
