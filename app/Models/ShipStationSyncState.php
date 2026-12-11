<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Where polling ShipStation stopped, and when it last ran. Global (not contract-owned) and not
 * audited: it is a bookmark that changes every few minutes and holds no customer data.
 *
 * @property int $id
 * @property string $name
 * @property CarbonImmutable|null $cursor_at
 * @property CarbonImmutable|null $last_run_at
 * @property CarbonImmutable|null $last_success_at
 * @property string|null $last_error
 * @property string|null $resume_list created or voided: the list a capped poll goes on with
 * @property int|null $resume_page the next page to read in that list
 * @property CarbonImmutable|null $resume_started_at when the capped poll began
 * @property bool $resume_held a shipment failed in the capped poll, so the bookmark must stay
 */
class ShipStationSyncState extends Model
{
    public const SHIPMENTS = 'shipments';

    /** @var string */
    protected $table = 'shipstation_sync_state';

    /** @var list<string> */
    protected $fillable = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['cursor_at' => 'immutable_datetime', 'last_run_at' => 'immutable_datetime', 'last_success_at' => 'immutable_datetime', 'resume_started_at' => 'immutable_datetime'];
    }

    public static function shipments(): self
    {
        $state = self::query()->where('name', self::SHIPMENTS)->first();

        if ($state === null) {
            $state = (new self)->forceFill(['name' => self::SHIPMENTS]);
            $state->save();
        }

        return $state;
    }
}
