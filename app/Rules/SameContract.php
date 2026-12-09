<?php

namespace App\Rules;

use App\Models\Concerns\BelongsToContract;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;

/**
 * The value must be the id of a record in the current contract. The contract scope does the
 * filtering, so a record of another contract reads as missing.
 */
class SameContract implements ValidationRule
{
    /**
     * @param  class-string<Model>  $model  a model that uses BelongsToContract
     */
    public function __construct(private string $model)
    {
        if (! in_array(BelongsToContract::class, class_uses_recursive($model), true)) {
            throw new \InvalidArgumentException("{$model} is not contract-owned.");
        }
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $this->model::query()->whereKey($value)->exists()) {
            $fail('The selected :attribute is not part of this contract.');
        }
    }
}
