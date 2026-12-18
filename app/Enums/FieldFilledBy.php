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

    /** What happens when this person fills the field in: the words of its (i). */
    public function tip(): string
    {
        return match ($this) {
            self::SouthernUniforms => 'Southern Uniforms staff fill this in. The client does not see it.',
            self::ClientAdmin => 'The client admin fills this in when they set up the account.',
            self::Orderer => 'The person ordering fills this in at checkout, on every order.',
        };
    }

    /** @return array<string, string> key => its (i) */
    public static function tips(): array
    {
        return array_column(array_map(fn (self $case): array => [$case->value, $case->tip()], self::cases()), 1, 0);
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return array_column(array_map(fn (self $case): array => [$case->value, $case->label()], self::cases()), 1, 0);
    }
}
