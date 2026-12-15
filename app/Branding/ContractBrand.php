<?php

namespace App\Branding;

use App\ContractEngine\ClientIdentity;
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
        public ?string $welcomeHeading = null,
        public ?string $welcomeMessage = null,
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

        $identity = app(ClientIdentity::class);
        $name = $identity->legalName($contract);
        $help = $identity->helpContact($contract);
        $primary = self::colour($contract->getAttribute('brand_primary'));
        $logo = $contract->getAttribute('brand_logo_path');
        $logo = is_string($logo) && preg_match(self::LOGO_PATH, $logo) === 1 ? $logo : null;

        return new self(
            $name,
            $primary ?? self::DEFAULT_PRIMARY,
            self::colour($contract->getAttribute('brand_accent')),
            $logo,
            null,
            is_string($help['email']) && filter_var($help['email'], FILTER_VALIDATE_EMAIL) !== false ? $help['email'] : null,
            $help['phone'],
            $name !== self::DEFAULT_NAME || $primary !== null || $logo !== null,
            self::text($contract->getAttribute('brand_welcome_heading')),
            self::text($contract->getAttribute('brand_welcome_message')),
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

    /**
     * The colour tokens the portal's Figma frames use, as CSS custom properties. Every value comes from
     * the validated #RRGGBB main colour, so nothing a contract admin typed reaches the page unchecked.
     *
     * @return array{'--brand-primary': string, '--brand-on-primary': string, '--brand-subtle': string, '--brand-subtle-fg': string}
     */
    public function tokens(): array
    {
        $subtle = self::mix($this->primary, '#FFFFFF', 0.92);
        $subtleFg = self::contrast($this->primary, $subtle) >= 4.5 ? strtolower($this->primary) : self::mix($this->primary, '#000000', 0.45);

        return [
            '--brand-primary' => strtolower($this->primary),
            '--brand-on-primary' => $this->isLight() ? '#0e1726' : '#ffffff',
            '--brand-subtle' => $subtle,
            '--brand-subtle-fg' => $subtleFg,
        ];
    }

    /** $share of $with blended into $hex, as lower-case #rrggbb. */
    private static function mix(string $hex, string $with, float $share): string
    {
        $a = array_map('hexdec', str_split(ltrim($hex, '#'), 2));
        $b = array_map('hexdec', str_split(ltrim($with, '#'), 2));

        return '#'.implode('', array_map(fn (int $x, int $y): string => sprintf('%02x', (int) round($x * (1 - $share) + $y * $share)), $a, $b));
    }

    /** WCAG contrast ratio of two #rrggbb colours. */
    private static function contrast(string $one, string $two): float
    {
        $luminance = static function (string $hex): float {
            $sum = 0.0;

            foreach ([0.2126, 0.7152, 0.0722] as $i => $weight) {
                $channel = hexdec(substr(ltrim($hex, '#'), $i * 2, 2)) / 255;
                $sum += $weight * ($channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4);
            }

            return $sum;
        };
        $high = max($luminance($one), $luminance($two));
        $low = min($luminance($one), $luminance($two));

        return ($high + 0.05) / ($low + 0.05);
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
