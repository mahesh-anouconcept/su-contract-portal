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
}
