<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Str;

/**
 * Builds the readable key a contract has in staff web addresses (/admin/contracts/harbour-hotels).
 * Lower-case words joined by hyphens, always holding a letter so it can never be mistaken for an
 * old numeric id, and unique. A slug is a label, not a secret: every access check stays.
 */
final class ContractSlug
{
    public const MAX_LENGTH = 80;

    /** @param Closure(string): bool $taken Is this slug already used by another contract? */
    public static function make(string $name, Closure $taken): string
    {
        $base = Str::of(Str::slug($name))->limit(self::MAX_LENGTH, '')->trim('-')->toString();

        if ($base === '') {
            $base = 'contract';
        } elseif (! preg_match('/[a-z]/', $base)) {
            $base = 'contract-'.$base;
        }

        $slug = $base;

        for ($n = 2; $taken($slug); $n++) {
            $suffix = '-'.$n;
            $slug = Str::of($base)->limit(self::MAX_LENGTH - strlen($suffix), '')->trim('-')->toString().$suffix;
        }

        return $slug;
    }
}
