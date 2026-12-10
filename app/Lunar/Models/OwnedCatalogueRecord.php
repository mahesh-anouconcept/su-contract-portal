<?php

namespace App\Lunar\Models;

use App\Exceptions\ContractMismatch;
use App\Lunar\Catalogue;
use App\Models\Concerns\BelongsToContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use LogicException;
use Lunar\Admin\Models\Staff;

trait OwnedCatalogueRecord
{
    use BelongsToContract {
        save as private saveForContract;
    }

    public static function bootOwnedCatalogueRecord(): void
    {
        static::saving(function (self $record): void {
            Catalogue::requireContract();
            $record->validateCatalogueWrite();
        });

        static::updating(function (self $record): void {
            if ($record->isDirty($record->getKeyName())) {
                throw new ContractMismatch;
            }
            $record->validateCatalogueWrite();
        });

        static::deleting(fn () => Catalogue::requireContract());
    }

    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            $this->guardWrite();
        }

        return $this->saveForContract($options);
    }

    /** @return CatalogueBuilder<$this> */
    public function newEloquentBuilder($query): CatalogueBuilder
    {
        return (new CatalogueBuilder($query))->setModel($this);
    }

    /** @param Builder<static> $query */
    protected function performInsert(Builder $query): bool
    {
        if ($query instanceof CatalogueBuilder) {
            $query->permitRecordWrite();
        }

        return parent::performInsert($query);
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function setKeysForSaveQuery($query): Builder
    {
        if ($query instanceof CatalogueBuilder) {
            $query->permitRecordWrite();
        }

        parent::setKeysForSaveQuery($query);

        return $query;
    }

    /** @param array<string, mixed> $extra */
    protected function incrementOrDecrement($column, $amount, $extra, $method): never
    {
        throw new LogicException('Catalogue writes must use audited model instances.');
    }

    /**
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $extra
     */
    protected function incrementOrDecrementEach(array $columns, array $extra, string $method): never
    {
        throw new LogicException('Catalogue writes must use audited model instances.');
    }

    protected function validateCatalogueWrite(): void {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function transformAudit(array $data): array
    {
        $data['contract_id'] = (int) ($this->getRawOriginal('contract_id') ?? $this->getAttribute('contract_id'));

        $staff = Auth::guard('staff')->user();
        if ($staff instanceof Staff) {
            $data['user_type'] = $staff->getMorphClass();
            $data['user_id'] = $staff->getKey();
        }

        return $data;
    }
}
