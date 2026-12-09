<?php

namespace App\Lunar\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
final class CatalogueBuilder extends Builder
{
    private bool $recordWrite = false;

    public function permitRecordWrite(): void
    {
        $this->recordWrite = true;
    }

    /** @param array<string, mixed> $values */
    public function update(array $values): int
    {
        $this->requireRecordWrite();

        return parent::update($values);
    }

    public function delete(): int
    {
        $this->requireRecordWrite();

        return parent::delete();
    }

    /**
     * @param  array<int, array<string, mixed>>  $values
     * @param  string|list<string>  $uniqueBy
     * @param  array<string, mixed>|list<string>|null  $update
     */
    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        throw new LogicException('Catalogue writes must use audited model instances.');
    }

    public function forceDelete(): int
    {
        $this->requireRecordWrite();

        return parent::forceDelete();
    }

    /** @param array<string, mixed> $extra */
    public function increment($column, $amount = 1, array $extra = []): never
    {
        throw new LogicException('Catalogue writes must use audited model instances.');
    }

    /** @param array<string, mixed> $extra */
    public function decrement($column, $amount = 1, array $extra = []): never
    {
        throw new LogicException('Catalogue writes must use audited model instances.');
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): never
    {
        throw new LogicException('Catalogue writes must use audited model instances.');
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): never
    {
        throw new LogicException('Catalogue writes must use audited model instances.');
    }

    /** @param array<int, mixed> $parameters */
    public function __call($method, $parameters): mixed
    {
        if (str_starts_with($method, 'insert') || in_array($method, ['truncate', 'updateOrInsert'], true)) {
            $this->requireRecordWrite();
        }

        return parent::__call($method, $parameters);
    }

    private function requireRecordWrite(): void
    {
        if (! $this->recordWrite) {
            throw new LogicException('Catalogue writes must use audited model instances.');
        }
    }
}
