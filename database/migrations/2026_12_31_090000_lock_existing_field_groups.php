<?php

use App\Models\FieldGroupControl;
use App\Models\LibraryBlock;
use Illuminate\Database\Migrations\Migration;

/**
 * Every field group is locked by default: a change needs a person with the control permission to unlock it with a one-time code.
 * Rows made before this rule are locked too, with nobody named as the locker, so any person with the permission may unlock them.
 * A group with no row counts as locked in code (FieldGroupControls::lockedByDefault). Each row is saved one by one, so the change is audited.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([FieldGroupControl::class, LibraryBlock::class] as $model) {
            $model::query()->withoutGlobalScopes()->where('locked', false)->each(function ($row): void {
                $row->locked = true;
                $row->locked_by = null;
                $row->save();
            });
        }
    }

    public function down(): void
    {
        // Nothing to undo: a lock can always be taken off again with the one-time code.
    }
};
