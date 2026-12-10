<?php

namespace App\Lunar\Models;

use App\Models\Concerns\AuditedWrites;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * One stock count change: who set the quantity, from what to what, and why. Written only by
 * App\Lunar\Staff\StockWrites together with the variant's new quantity.
 *
 * @property int $id
 * @property int $product_variant_id
 * @property int $staff_id
 * @property int $previous_quantity
 * @property int $new_quantity
 * @property string $reason
 */
final class StockMovement extends Model implements AuditableContract
{
    use Auditable, AuditedWrites;

    /** @var list<string> */
    protected $fillable = ['product_variant_id', 'staff_id', 'previous_quantity', 'new_quantity', 'reason'];
}
