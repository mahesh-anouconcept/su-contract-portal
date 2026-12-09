<?php

namespace App\Models\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * BelongsTo for audited models. rawUpdate() (used by touch()) runs an unscoped bulk update with no
 * model events, so it would skip the contract check and the audit: refused.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends BelongsTo<TRelatedModel, TDeclaringModel>
 */
class GuardedBelongsTo extends BelongsTo
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function rawUpdate(array $attributes = []): never
    {
        throw new LogicException('Relationship bulk updates (touch, rawUpdate) skip auditing and are not allowed.');
    }
}
