<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * The ledger of Stripe events already received (rule 4). Not contract-owned: a row is claimed
 * before the contract is known. It is not an audited model: the row is the record, it is written
 * and settled in the processing transaction, and it is never changed or deleted afterwards.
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
        foreach (['updating', 'deleting'] as $event) {
            static::registerModelEvent($event, fn () => throw new LogicException('Stripe event rows are not changed once written.'));
        }
    }
}
