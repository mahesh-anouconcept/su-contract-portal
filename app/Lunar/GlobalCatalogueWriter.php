<?php

namespace App\Lunar;

use App\Exceptions\StaleRecord;
use App\Models\Audit;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Events\NullDispatcher;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use LogicException;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Product;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;
use Lunar\Models\ProductVariant;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/** Internal writer for trusted catalogue actions. Phase A exposes no callers or file operations. */
final class GlobalCatalogueWriter
{
    public function save(Product|ProductVariant|ProductOption|ProductOptionValue|Media $record): void
    {
        $staff = Auth::guard('staff')->user();
        if (! $staff instanceof Staff) {
            throw new AuthorizationException;
        }

        Gate::forUser($staff)->authorize('write-lunar-catalogue', $record);

        $dispatcher = $record::getEventDispatcher();
        $connection = $record->getConnectionName() ?? DB::getDefaultConnection();
        if ($dispatcher === null || $dispatcher instanceof NullDispatcher
            || $connection !== (config('audit.drivers.database.connection') ?? DB::getDefaultConnection())) {
            throw new LogicException('Catalogue writes must run with events on the audit connection.');
        }

        if ($record instanceof Media && (! $record->exists || array_diff(array_keys($record->getDirty()), ['name', 'order_column']) !== [])) {
            throw new LogicException('Only existing media titles and display order can be edited by this writer.');
        }

        DB::usingConnection($connection, fn () => DB::transaction(function () use ($record, $staff): void {
            $before = [];
            if ($record->exists) {
                if ($record->isDirty($record->getKeyName())) {
                    throw new StaleRecord;
                }

                $current = $record->newQuery()->whereKey($record->getKey())->lockForUpdate()->first();
                if ($current === null) {
                    throw new StaleRecord;
                }

                $before = $current->getRawOriginal();
                foreach (array_keys($record->getDirty()) as $attribute) {
                    if ((string) ($before[$attribute] ?? '') !== (string) $record->getRawOriginal($attribute)) {
                        throw new StaleRecord;
                    }
                }
            }

            if (! $record->save()) {
                throw new LogicException('The catalogue write was refused.');
            }

            $after = $record->newQuery()->whereKey($record->getKey())->firstOrFail()->getRawOriginal();
            if ($before !== $after) {
                Audit::query()->create([
                    'contract_id' => null,
                    'user_type' => $staff->getMorphClass(),
                    'user_id' => $staff->getKey(),
                    'event' => $before === [] ? 'created' : 'updated',
                    'auditable_type' => $record->getMorphClass(),
                    'auditable_id' => $record->getKey(),
                    'old_values' => $before,
                    'new_values' => $after,
                ]);
            }
        }));
    }
}
