<?php

namespace App\Restore;

use App\Models\Audit;
use Illuminate\Database\Eloquent\Model;

/**
 * Laravel Auditing writes a `restored` row with no before values. RecycleBin remembers, for the
 * record it is about to restore, what each field it changes held before and holds after; the
 * Audit model reads it back when that `restored` row is created, so the row records
 * `old_values` (deleted_at and every field prepared for the restore) and `new_values`.
 * Values are held only for the length of one restore, in this process.
 */
final class RestoreAuditValues
{
    /** @var array<string, array{old: array<string, mixed>, new: array<string, mixed>}> */
    private static array $pending = [];

    /** Call after prepareRestore() and before restore(): the changes are then still unsaved. */
    public static function remember(Model $record): void
    {
        $exclude = method_exists($record, 'getAuditExclude') ? (array) $record->getAuditExclude() : [];
        $keys = array_values(array_diff([...array_keys($record->getDirty()), 'deleted_at'], $exclude));
        $old = [];
        $new = [];

        foreach ($keys as $key) {
            $old[$key] = $record->getRawOriginal($key);
            $new[$key] = $key === 'deleted_at' ? null : ($record->getAttributes()[$key] ?? null);
        }

        self::$pending[self::key($record->getMorphClass(), $record->getKey())] = ['old' => $old, 'new' => $new];
    }

    public static function forget(Model $record): void
    {
        unset(self::$pending[self::key($record->getMorphClass(), $record->getKey())]);
    }

    /** Replaces the values of a `restored` audit row that RecycleBin prepared. */
    public static function apply(Audit $audit): void
    {
        $key = self::key((string) $audit->auditable_type, $audit->auditable_id);

        if ($audit->event !== 'restored' || ! isset(self::$pending[$key])) {
            return;
        }

        $audit->old_values = self::$pending[$key]['old'];
        $audit->new_values = self::$pending[$key]['new'];
    }

    private static function key(string $type, mixed $id): string
    {
        return $type.':'.$id;
    }
}
