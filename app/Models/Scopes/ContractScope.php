<?php

namespace App\Models\Scopes;

use App\Support\ContractContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Limits every query to the current contract. With no contract set it throws (deny by default),
 * never returning every contract's rows.
 *
 * @implements Scope<Model>
 */
class ContractScope implements Scope
{
    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('contract_id'), app(ContractContext::class)->id());
    }
}
