<?php

namespace App\Lunar\Staff;

use App\Lunar\GlobalCatalogueWriter;
use ArrayObject;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Lunar\Models\Language;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;

/**
 * The only way staff add options (Size, Colour) and add or rename their values (S, M, L, XL). Each
 * call checks the permission, validates, and writes through GlobalCatalogueWriter, which checks the
 * `write-lunar-catalogue` gate and writes the audit row in the same transaction. Values are never
 * deleted here, because variants point at them.
 */
final class OptionWrites
{
    use ActsAsStaff;

    public const CREATE_OPTION_PERMISSION = 'Create:ProductOption';

    public const VALUES_PERMISSION = 'Manage:ProductOptionValues';

    public function __construct(private readonly GlobalCatalogueWriter $writer) {}

    public function addOption(string $name, string $handle): ProductOption
    {
        $this->actor(self::CREATE_OPTION_PERMISSION); // the gate also needs VALUES_PERMISSION
        $clean = $this->validated(['name' => self::plain($name), 'handle' => mb_strtolower(self::plain($handle))], [
            'name' => ['required', 'string', 'max:60'],
            'handle' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique((new ProductOption)->getTable(), 'handle')],
        ]);

        $option = new ProductOption;
        $option->forceFill([
            'name' => [self::locale() => $clean['name']],
            'label' => [self::locale() => $clean['name']],
            'handle' => $clean['handle'],
            'shared' => true,
        ]);
        $this->writer->save($option);

        return $option;
    }

    public function addValue(int $optionId, string $name): ProductOptionValue
    {
        $this->actor(self::VALUES_PERMISSION);
        $clean = $this->validated(['name' => self::plain($name)], ['name' => ['required', 'string', 'max:60']]);

        return DB::transaction(function () use ($optionId, $clean): ProductOptionValue {
            $option = ProductOption::query()->whereKey($optionId)->lockForWrite()->firstOrFail();
            $this->refuseDuplicate($option, $clean['name'], null);

            $value = new ProductOptionValue;
            $value->forceFill([
                'product_option_id' => $option->getKey(),
                'name' => [self::locale() => $clean['name']],
                'position' => ((int) ProductOptionValue::query()->where('product_option_id', $option->getKey())->max('position')) + 1,
            ]);
            $this->writer->save($value);

            return $value;
        });
    }

    public function renameValue(int $valueId, string $name): ProductOptionValue
    {
        $this->actor(self::VALUES_PERMISSION);
        $clean = $this->validated(['name' => self::plain($name)], ['name' => ['required', 'string', 'max:60']]);

        return DB::transaction(function () use ($valueId, $clean): ProductOptionValue {
            $value = ProductOptionValue::query()->whereKey($valueId)->lockForWrite()->firstOrFail();
            $option = ProductOption::query()->whereKey($value->product_option_id)->lockForWrite()->firstOrFail();
            $this->refuseDuplicate($option, $clean['name'], $value->getKey());

            $names = $value->getAttribute('name');
            $value->forceFill(['name' => [...($names instanceof ArrayObject ? $names->getArrayCopy() : []), self::locale() => $clean['name']]]);
            $this->writer->save($value);

            return $value;
        });
    }

    /** Set or clear the colour swatch of a value (#RRGGBB). Audited by GlobalCatalogueWriter. */
    public function setSwatch(int $valueId, ?string $hex): ProductOptionValue
    {
        $this->actor(self::VALUES_PERMISSION);
        $hex = $hex === null || trim($hex) === '' ? null : mb_strtoupper(trim($hex));
        $clean = $this->validated(['swatch_hex' => $hex], ['swatch_hex' => ['nullable', 'string', 'regex:/^#[0-9A-F]{6}$/']]);

        return DB::transaction(function () use ($valueId, $clean): ProductOptionValue {
            $value = ProductOptionValue::query()->whereKey($valueId)->lockForWrite()->firstOrFail();
            $value->forceFill(['swatch_hex' => $clean['swatch_hex']]);
            $this->writer->save($value);

            return $value;
        });
    }

    private function refuseDuplicate(ProductOption $option, string $name, ?int $ignoreId): void
    {
        $taken = ProductOptionValue::query()->where('product_option_id', $option->getKey())
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))->get()
            ->contains(fn (ProductOptionValue $value): bool => mb_strtolower((string) $value->translate('name')) === mb_strtolower($name));

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'This option already has a value with that name.']);
        }
    }

    private static function plain(string $value): string
    {
        return trim((string) preg_replace('/\p{Cc}/u', '', $value));
    }

    private static function locale(): string
    {
        return Language::query()->where('default', true)->value('code') ?? 'en';
    }
}
