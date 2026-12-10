<?php

namespace App\Models\Concerns;

use LogicException;

/** For MoneyRecord models: any delete is refused. Corrections are new entries. */
trait RefusesDeletion
{
    public static function bootRefusesDeletion(): void
    {
        static::deleting(fn () => throw new LogicException(static::class.' rows are never deleted. Add a correcting entry instead.'));
    }
}
