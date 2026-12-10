<?php

namespace App\Restore;

use App\Models\Membership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Soft deletes plus the safe defaults of Recoverable: staff only, nothing rebuildable, no parents.
 * A model opts in to more by overriding the method.
 */
trait RecycleBinRecord
{
    use SoftDeletes;

    public static function clientMayRestore(): bool
    {
        return false;
    }

    /** @return list<string> */
    public static function rebuildable(): array
    {
        return [];
    }

    /** @return array<string, list<mixed>> */
    public static function rebuildRules(): array
    {
        return [];
    }

    /** @return list<Model|null> */
    public function restoreParents(): array
    {
        return [];
    }

    public function checkRestore(?Membership $by): void {}

    /** @param  array<string, mixed>  $values */
    public function checkRebuild(array $values): void {}

    public function prepareRestore(): void {}

    public function afterRestore(): void {}
}
