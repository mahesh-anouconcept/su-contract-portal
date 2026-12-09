<?php

namespace App\Models\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * HasMany for audited models. rawUpdate() (used by touch()) runs an unscoped bulk update with no
 * model events, so it would skip the contract check and the audit: refused.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends HasMany<TRelatedModel, TDeclaringModel>
 */
class GuardedHasMany extends HasMany
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function rawUpdate(array $attributes = []): never
    {
        throw new LogicException('Relationship bulk updates (touch, rawUpdate) skip auditing and are not allowed.');
    }
}
