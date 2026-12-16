<?php

namespace App\Branding;

use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\StaffActor;
use App\Enums\ContractStatus;
use App\Models\Contract;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;

/**
 * Southern Uniforms staff set a contract's colours, logo and sign-in heading and message. The client's name and help contact are not set here: they come from the contract's Client group (ClientIdentity).
 * Colours must be exactly #RRGGBB, and white text on the primary colour must pass WCAG AA (4.5:1).
 * A logo is a PNG, JPG or WebP of at most 1 MB and 2000x2000 pixels (so at most 4 million in total). It is decoded and re-encoded
 * as a new PNG under a random name, which strips anything hidden in the file. SVG is refused.
 * The previous logo file is kept, so a change can be undone by restoring the old path from the audit.
 */
final class ContractBranding
{
    public const PERMISSION = 'Update:ContractBranding';

    public const VIEW_PERMISSION = 'ViewAny:ContractBranding';

    public const MAX_KILOBYTES = 1024;

    public const MAX_SIDE = 2000;

    private const TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP];

    /**
     * @param  array<string, mixed>  $input  brand_primary, brand_accent, brand_welcome_heading, brand_welcome_message, remove_logo
     */
    public function save(Contract $contract, array $input, ?UploadedFile $logo, Staff $by): Contract
    {
        // Permission first: a person who may not save must never get a logo written to disk. The same check runs again under the row lock below.
        StaffActor::require($by, self::PERMISSION);

        $valid = self::validate($input);

        if ($logo !== null && $logo->getRealPath() === false) {
            throw ValidationException::withMessages(['logo' => 'The logo could not be read. Try uploading it again.']);
        }

        $newPath = $logo === null ? null : self::storeLogo($logo);

        try {
            return DB::transaction(function () use ($contract, $valid, $newPath, $by): Contract {
                StaffActor::require($by, self::PERMISSION);
                $locked = Contract::query()->whereKey($contract->getKey())->lockForWrite()->firstOrFail();

                if ($locked->status === ContractStatus::Archived) {
                    throw new ContractRulesRefused('This contract is archived, so it can’t be changed.');
                }

                $fields = Arr::except($valid, ['remove_logo']);

                if ($newPath !== null) {
                    $fields['brand_logo_path'] = $newPath;
                } elseif ($valid['remove_logo']) {
                    $fields['brand_logo_path'] = null;
                }

                $locked->forceFill($fields)->save();

                return $locked;
            });
        } catch (\Throwable $failed) {
            if ($newPath !== null) {
                Storage::disk('local')->delete($newPath);
            }

            throw $failed;
        }
    }

    /**
     * Creates or replaces the contract's sign-in entry key. Every earlier branded sign-in and logo
     * address stops working at once. Audited like any other change.
     */
    public function rotateEntryKey(Contract $contract, Staff $by): Contract
    {
        return DB::transaction(function () use ($contract, $by): Contract {
            StaffActor::require($by, self::PERMISSION);
            $locked = Contract::query()->whereKey($contract->getKey())->lockForWrite()->firstOrFail();
            $locked->forceFill(['entry_key' => Str::random(24)])->save();

            return $locked;
        });
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'brand_primary' => ['nullable', 'string', 'regex:'.ContractBrand::HEX],
            'brand_accent' => ['nullable', 'string', 'regex:'.ContractBrand::HEX],
            'brand_welcome_heading' => ['nullable', 'string', 'max:80'],
            'brand_welcome_message' => ['nullable', 'string', 'max:200'],
            'remove_logo' => ['boolean'],
        ];
    }

    /**
     * White text on this colour: contrast ratio against #FFFFFF (WCAG 2.x).
     */
    public static function contrastWithWhite(string $hex): float
    {
        [$red, $green, $blue] = array_map(function (string $part): float {
            $channel = hexdec($part) / 255;

            return $channel <= 0.03928 ? $channel / 12.92 : (($channel + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1), 2));

        return 1.05 / (0.2126 * $red + 0.7152 * $green + 0.0722 * $blue + 0.05);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function validate(array $input): array
    {
        // Colours are never cleaned up: anything that is not exactly #RRGGBB is refused.
        $plain = [];

        foreach ($input as $key => $value) {
            $plain[$key] = is_string($value) && ! in_array($key, ['brand_primary', 'brand_accent'], true) ? (ContractSnapshot::plain($value) ?: null) : ($value === '' ? null : $value);
        }

        $valid = Validator::make($plain, self::rules(), [
            'brand_primary.regex' => 'Use a colour written as #RRGGBB, for example #242256.',
            'brand_accent.regex' => 'Use a colour written as #RRGGBB, for example #8FB949.',
        ])
            ->after(function ($validator) use ($plain): void {
                $primary = $plain['brand_primary'] ?? null;

                if (is_string($primary) && preg_match(ContractBrand::HEX, $primary) === 1 && self::contrastWithWhite($primary) < 4.5) {
                    $validator->errors()->add('brand_primary', 'White text is hard to read on this colour. Choose a darker colour.');
                }
            })
            ->validate();

        $fields = [];

        foreach (['brand_primary', 'brand_accent', 'brand_welcome_heading', 'brand_welcome_message'] as $field) {
            $value = $valid[$field] ?? null;
            $fields[$field] = is_string($value) && str_starts_with($value, '#') ? strtoupper($value) : $value;
        }

        $fields['remove_logo'] = (bool) ($valid['remove_logo'] ?? false);

        return $fields;
    }

    /** Checks the upload, re-encodes it as a PNG and stores it under a random name. Returns the path. */
    private static function storeLogo(UploadedFile $file): string
    {
        Validator::make(['logo' => $file], [
            'logo' => ['file', 'max:'.self::MAX_KILOBYTES, 'mimetypes:image/png,image/jpeg,image/webp'],
        ], [
            'logo.max' => 'The logo must be 1 MB or smaller.',
            'logo.mimetypes' => 'The logo must be a PNG, JPG or WebP image. SVG is not accepted.',
        ])->validate();

        $bytes = (string) file_get_contents((string) $file->getRealPath());
        $info = @getimagesizefromstring($bytes);

        if ($info === false || ! in_array($info[2], self::TYPES, true)) {
            throw ValidationException::withMessages(['logo' => 'The logo must be a PNG, JPG or WebP image. SVG is not accepted.']);
        }

        if ($info[0] > self::MAX_SIDE || $info[1] > self::MAX_SIDE) {
            throw ValidationException::withMessages(['logo' => 'The logo can be at most 2000 by 2000 pixels.']);
        }

        $image = @imagecreatefromstring($bytes);

        if ($image === false) {
            throw ValidationException::withMessages(['logo' => 'The logo could not be read as an image.']);
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        ob_start();
        $encoded = imagepng($image);
        $png = (string) ob_get_clean();

        if (! $encoded || $png === '') {
            throw new ContractRulesRefused('The logo could not be saved.');
        }

        $path = 'brand/'.Str::lower(bin2hex(random_bytes(20))).'.png';
        Storage::disk('local')->put($path, $png);

        return $path;
    }
}
