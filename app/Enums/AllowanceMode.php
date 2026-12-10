<?php

namespace App\Enums;

/** When a new contract version's allowance changes reach people's balances (12A posts them). */
enum AllowanceMode: string
{
    case NextReset = 'next_reset';
    case ApplyNow = 'apply_now';

    public function label(): string
    {
        return match ($this) {
            self::NextReset => 'From the next reset',
            self::ApplyNow => 'Apply now (when this version goes live)',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $case): array => [$case->value, $case->label()], self::cases()), 1, 0);
    }
}
