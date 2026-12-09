<?php

namespace App\Models\Collections;

use App\Models\Contracts\ContractOwned;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Collection::fresh() reloads without global scopes, so every model is checked before and after.
 *
 * @template TKey of array-key
 * @template TModel of Model
 *
 * @extends Collection<TKey, TModel>
 */
class ContractCollection extends Collection
{
    /**
     * @param  array<array-key, string>|string  $with
     * @return static
     */
    public function fresh($with = [])
    {
        foreach ($this->items as $model) {
            if ($model instanceof ContractOwned) {
                $model->assertReloadable();
            }
        }

        $fresh = parent::fresh($with);

        foreach ($fresh->all() as $model) {
            if ($model instanceof ContractOwned) {
                $model->assertInCurrentContract();
            }
        }

        return $fresh;
    }
}
