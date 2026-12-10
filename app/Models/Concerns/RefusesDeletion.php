<?php

namespace App\Models\Concerns;

use LogicException;

/** For MoneyRecord models and contracts: any delete is refused. Corrections are new entries; contracts are archived. */
trait RefusesDeletion
{
    public static function bootRefusesDeletion(): void
    {
        static::deleting(fn () => throw new LogicException(static::class.' records are never deleted. Add a correcting entry, or archive it.'));
    }
}
