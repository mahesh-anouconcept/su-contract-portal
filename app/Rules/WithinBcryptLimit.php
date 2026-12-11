<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Refuses a password over 72 bytes (ASVS 2.1.2, 2.4.1). Bcrypt silently ignores everything past byte
 * 72, so a longer password would be accepted but only partly checked. This rule goes when the hashing
 * driver moves to Argon2id (S2c). Bytes, not characters: accented and non-Latin letters take 2 to 4.
 */
final class WithinBcryptLimit implements ValidationRule
{
    public const MAX_BYTES = 72;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && strlen($value) > self::MAX_BYTES) {
            $fail('The :attribute must be at most 72 bytes. Long passwords and letters outside A to Z count as more than one byte each.');
        }
    }
}
