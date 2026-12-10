<?php

namespace App\Restore;

use App\Models\Membership;
use Illuminate\Database\Eloquent\Model;

/**
 * A client-owned record that goes to the recycle bin instead of being removed, and can be
 * restored by RecycleBin. Models use the RecycleBinRecord trait and override what they need.
 *
 * @method static \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> onlyTrashed()
 * @method static \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model> withTrashed()
 * @method bool|null restore()
 * @method bool trashed()
 */
interface Recoverable
{
    /** What the recycle bin calls this kind of record, for example "Account". */
    public static function recycleTypeLabel(): string;

    /** A short name for this record in lists. */
    public function recycleLabel(): string;

    /** May a client main admin with the restore flag restore this kind of record? */
    public static function clientMayRestore(): bool;

    /**
     * The only fields "rebuild from audit" may change. Never contract_id, credentials, MFA,
     * tokens, access flags or money.
     *
     * @return list<string>
     */
    public static function rebuildable(): array;

    /**
     * Validation rules for rebuilt values, run inside the record's contract. A field that points at
     * another record must use the SameContract rule.
     *
     * @return array<string, list<mixed>>
     */
    public static function rebuildRules(): array;

    /**
     * Records that must be live for this one to come back. A deleted parent refuses the restore.
     *
     * @return list<Model|null>
     */
    public function restoreParents(): array;

    /** Refuses (RestoreRefused) when this record may not come back as it is. $by is the client restorer, or null for staff. */
    public function checkRestore(?Membership $by): void;

    /**
     * Refuses (RestoreRefused) when writing these rebuilt values would clash with a live record.
     * Runs before any code is spent.
     *
     * @param  array<string, mixed>  $values
     */
    public function checkRebuild(array $values): void;

    /** Sets what must change as the record comes back (for example deactivated, access cleared). Does not save. */
    public function prepareRestore(): void;

    /** Runs after the record is back, in the same transaction. */
    public function afterRestore(): void;
}
