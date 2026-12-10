<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The ledger of Stripe events already received (rule 4). Not contract-owned: a row is claimed
 * before the contract is known. It is not an audited model: the row is the record, it is written
 * and settled in the processing transaction, and its outcome is written once, and it is never deleted.
 *
 * @property int $id
 * @property string $stripe_event_id
 * @property string $type
 * @property string $outcome
 */
class StripeEvent extends Model
{
    /** @var list<string> */
    protected $fillable = ['stripe_event_id', 'type', 'outcome'];

    protected static function booted(): void
    {
        // The one allowed change: a received row gets its outcome, once. The database trigger says the same.
        static::updating(function (self $event): void {
            if ($event->getOriginal('outcome') !== 'received' || array_diff(array_keys($event->getDirty()), ['outcome', 'updated_at']) !== []) {
                throw new LogicException('A Stripe event row only takes its outcome, once.');
            }
        });

        static::deleting(fn () => throw new LogicException('Stripe event rows are never deleted.'));
    }
}
