<?php

namespace App\Filament;

use Filament\Forms\Components\TextInput;

/**
 * A dollars box for a value stored as integer cents: people type 12.50, the contract keeps 1250.
 * Anything that isn't a plain amount with at most two decimals is passed on as typed, so the
 * server-side rules refuse it.
 */
final class MoneyInput
{
    public static function make(string $name): TextInput
    {
        return TextInput::make($name)
            ->prefix('$')
            ->inputMode('decimal')
            ->placeholder('0.00')
            ->formatStateUsing(fn (mixed $state): mixed => is_int($state) ? number_format($state / 100, 2, '.', '') : $state)
            ->dehydrateStateUsing(fn (mixed $state): mixed => self::toCents($state));
    }

    public static function toCents(mixed $state): mixed
    {
        if (is_int($state) || $state === null || $state === '') {
            return $state === '' ? null : $state;
        }

        if (! is_string($state) && ! is_float($state)) {
            return $state;
        }

        $typed = trim((string) $state);

        if (preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', $typed, $found) !== 1) {
            return $typed;
        }

        return ((int) $found[1] * 100) + (int) str_pad($found[2] ?? '', 2, '0');
    }
}
