<?php

namespace App\Enums;

/** Who fills in a contract's own field. Only "the person ordering" sees it at checkout. */
enum FieldFilledBy: string
{
    case SouthernUniforms = 'southern_uniforms';
    case ClientAdmin = 'client_admin';
    case Orderer = 'orderer';

    public function label(): string
    {
        return match ($this) {
            self::SouthernUniforms => 'Southern Uniforms',
            self::ClientAdmin => 'The client admin',
            self::Orderer => 'The person ordering',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $case): array => [$case->value, $case->label()], self::cases()), 1, 0);
    }
}
