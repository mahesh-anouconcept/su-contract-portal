<?php

namespace App\Branding;

use App\Models\Contract;
use Illuminate\Support\Facades\Storage;

/**
 * What a contract's client panel looks like. Every value is checked again when read, so nothing
 * that is not a strict #RRGGBB colour or a stored logo of ours ever reaches CSS, a style attribute
 * or a file path, even if a row was changed outside the app.
 */
final readonly class ContractBrand
{
    public const DEFAULT_NAME = 'Southern Uniforms';

    public const DEFAULT_PRIMARY = '#242256';

    public const HEX = '/^#[0-9A-Fa-f]{6}\z/';

    public const LOGO_PATH = '/^brand\/[0-9a-f]{40}\.png\z/';

    public function __construct(
        public string $name,
        public string $primary,
        public ?string $accent,
        public ?string $logoPath,
        public ?string $helpName,
        public ?string $helpEmail,
        public ?string $helpPhone,
        public bool $isCustom,
    ) {}

    public static function default(): self
    {
        return new self(self::DEFAULT_NAME, self::DEFAULT_PRIMARY, null, null, null, null, null, false);
    }

    public static function for(?Contract $contract): self
    {
        if ($contract === null) {
            return self::default();
        }

        $name = trim((string) $contract->getAttribute('brand_name'));
        $primary = self::colour($contract->getAttribute('brand_primary'));
        $logo = $contract->getAttribute('brand_logo_path');
        $logo = is_string($logo) && preg_match(self::LOGO_PATH, $logo) === 1 ? $logo : null;
        $email = $contract->getAttribute('help_email');

        return new self(
            $name !== '' ? $name : self::DEFAULT_NAME,
            $primary ?? self::DEFAULT_PRIMARY,
            self::colour($contract->getAttribute('brand_accent')),
            $logo,
            self::text($contract->getAttribute('help_name')),
            is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : null,
            self::text($contract->getAttribute('help_phone')),
            $name !== '' || $primary !== null || $logo !== null,
        );
    }

    /** The logo file's bytes, or null (no logo, or the file is missing). */
    public function logoContents(): ?string
    {
        if ($this->logoPath === null || ! Storage::disk('local')->exists($this->logoPath)) {
            return null;
        }

        return Storage::disk('local')->get($this->logoPath);
    }

    /** True when the main colour is light enough that dark text reads better on it (WCAG relative luminance). */
    public function isLight(): bool
    {
        $linear = static function (string $pair): float {
            $channel = hexdec($pair) / 255;

            return $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        };
        $hex = ltrim($this->primary, '#');

        return 0.2126 * $linear(substr($hex, 0, 2)) + 0.7152 * $linear(substr($hex, 2, 2)) + 0.0722 * $linear(substr($hex, 4, 2)) > 0.4;
    }

    public function hasHelp(): bool
    {
        return $this->helpName !== null || $this->helpEmail !== null || $this->helpPhone !== null;
    }

    private static function colour(mixed $value): ?string
    {
        return is_string($value) && preg_match(self::HEX, $value) === 1 ? strtoupper($value) : null;
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim((string) preg_replace('/\p{Cc}/u', '', $value)) : '';

        return $text === '' ? null : $text;
    }
}
