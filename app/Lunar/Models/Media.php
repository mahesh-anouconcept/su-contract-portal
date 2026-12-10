<?php

namespace App\Lunar\Models;

use App\Models\Concerns\AuditedWrites;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;

/** Lunar's media record with every write (upload, reorder, delete) audited. */
final class Media extends SpatieMedia implements AuditableContract
{
    use Auditable, AuditedWrites;

    /**
     * Conversion jobs save one instance several times. Postgres rewrites the spacing of stored
     * JSON, so the instance's own copy would no longer match the row and the stale-record check
     * would refuse the next save. Reload the row first.
     */
    public function markAsConversionGenerated(string $conversionName): static
    {
        $this->setRawAttributes(static::query()->whereKey($this->getKey())->firstOrFail()->getAttributes(), true);

        return parent::markAsConversionGenerated($conversionName);
    }
}
