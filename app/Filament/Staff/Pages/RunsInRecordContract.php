<?php

namespace App\Filament\Staff\Pages;

use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Model;

/**
 * For staff inboxes that list records from many contracts. When an action is cancelled or refused,
 * Filament reloads the record, and a contract-owned record cannot be reloaded outside its own contract.
 * This reloads it inside the contract the reader loaded it with, so a refused action never ends in an error page.
 */
trait RunsInRecordContract
{
    protected function discardUnsavedRecordChanges(mixed $record, bool $hasSucceeded = false): void
    {
        $contract = $record instanceof Model && $record->relationLoaded('contract') ? $record->getRelation('contract') : null;

        if (! $contract instanceof Contract) {
            parent::discardUnsavedRecordChanges($record, $hasSucceeded);

            return;
        }

        app(ContractContext::class)->run($contract, fn () => parent::discardUnsavedRecordChanges($record, $hasSucceeded));
    }
}
