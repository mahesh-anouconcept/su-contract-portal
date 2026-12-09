<?php

namespace App\Models\Concerns;

use App\Exceptions\StaleRecord;
use LogicException;

/**
 * Every write of an audited model runs in one transaction with its audit row, and an update is
 * refused if the row changed since it was loaded (so audit "old values" are always the real ones).
 * Writes that skip model events would skip ownership checks and auditing, so they are refused.
 */
trait AuditedWrites
{
    /**
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        return $this->getConnection()->transaction(function () use ($options): bool {
            if ($this->exists && $this->isDirty()) {
                $this->guardWrite();
                $this->assertNotStale();
            }

            return parent::save($options);
        });
    }

    public function delete(): ?bool
    {
        return $this->getConnection()->transaction(function (): ?bool {
            if ($this->exists) {
                $this->guardWrite();
            }

            return parent::delete();
        });
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function incrementOrDecrement($column, $amount, $extra, $method): mixed
    {
        return $this->getConnection()->transaction(
            fn (): mixed => parent::incrementOrDecrement($column, $amount, $extra, $method)
        );
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    protected function incrementOrDecrementEach(array $columns, array $extra, string $method): mixed
    {
        return $this->getConnection()->transaction(
            fn (): mixed => parent::incrementOrDecrementEach($columns, $extra, $method)
        );
    }

    /** @param  array<string, mixed>  $options */
    public function saveQuietly(array $options = []): never
    {
        $this->refuseQuietWrite();
    }

    public function deleteQuietly(): never
    {
        $this->refuseQuietWrite();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $options
     */
    public function updateQuietly(array $attributes = [], array $options = []): never
    {
        $this->refuseQuietWrite();
    }

    /**
     * @param  array<string, mixed>  $options
     * @param  array<int, string>|string|null  $uniqueBy
     */
    public function saveOrIgnore(array $options = [], array|string|null $uniqueBy = null): never
    {
        $this->refuseQuietWrite();
    }

    /** @param  array<string, mixed>  $extra */
    protected function incrementQuietly($column, $amount = 1, array $extra = []): never
    {
        $this->refuseQuietWrite();
    }

    /** @param  array<string, mixed>  $extra */
    protected function decrementQuietly($column, $amount = 1, array $extra = []): never
    {
        $this->refuseQuietWrite();
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    protected function incrementEachQuietly(array $columns, array $extra = []): never
    {
        $this->refuseQuietWrite();
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    protected function decrementEachQuietly(array $columns, array $extra = []): never
    {
        $this->refuseQuietWrite();
    }

    /** Checks before any write to an existing record. Models that need more (ownership) override it. */
    protected function guardWrite(): void {}

    private function refuseQuietWrite(): never
    {
        throw new LogicException(static::class.' is audited: writes that skip model events are not allowed.');
    }

    private function assertNotStale(): void
    {
        $columns = array_keys($this->getDirty());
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
