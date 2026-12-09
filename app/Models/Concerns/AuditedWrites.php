<?php

namespace App\Models\Concerns;

use App\Exceptions\StaleRecord;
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

        return $this->getConnection()->transaction(function (): ?bool {
            if ($this->exists) {
                $this->guardWrite();
                // The delete audit records the loaded values, so they must be the row's real values.
                $this->assertNotStale(array_keys($this->getRawOriginal()));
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
        $current = $this->newQuery()->whereKey($this->getKey())->lockForUpdate()->first($columns);

        if ($current === null) {
            throw new StaleRecord;
        }

        foreach ($columns as $column) {
            if ((string) $current->getRawOriginal($column) !== (string) $this->getRawOriginal($column)) {
                throw new StaleRecord;
            }
        }
    }
}
