<?php

namespace App\Lunar;

use App\Audit\AuditRow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Lunar\Models\Country;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\ProductType;
use Lunar\Models\TaxClass;
use Lunar\Models\TaxRate;
use Lunar\Models\TaxRateAmount;
use Lunar\Models\TaxZone;
use Lunar\Models\TaxZoneCountry;

/**
 * The reference records the catalogue cannot work without: a default language, the AUD currency, a
 * product type, and a default tax class with 10% GST in an Australian tax zone. It adds only what
 * is missing and never changes what exists, so running it again is safe. Each record written gets
 * its own audit row (actor: the system), in the same transaction.
 */
final class ReferenceData
{
    public function provision(): void
    {
        DB::transaction(function (): void {
            if (! Language::query()->where('default', true)->exists()) {
                $this->create(new Language, ['code' => 'en', 'name' => 'English', 'default' => true]);
            }

            if (! Currency::query()->where('code', 'AUD')->exists()) {
                $this->create(new Currency, [
                    'code' => 'AUD', 'name' => 'Australian Dollar', 'exchange_rate' => 1, 'decimal_places' => 2,
                    'enabled' => true, 'default' => ! Currency::query()->where('default', true)->exists(),
                ]);
            }

            if (! ProductType::query()->exists()) {
                $this->create(new ProductType, ['name' => 'Apparel']);
            }

            $this->provisionGst();
        });
    }

    private function provisionGst(): void
    {
        $class = TaxClass::query()->where('default', true)->first()
            ?? $this->create(new TaxClass, ['name' => 'Default', 'default' => true]);

        $zone = TaxZone::query()->where('default', true)->first();

        if ($zone === null) {
            $country = Country::query()->where('iso3', 'AUS')->first()
                ?? $this->create(new Country, [
                    'name' => 'Australia', 'iso3' => 'AUS', 'iso2' => 'AU', 'phonecode' => '61', 'capital' => 'Canberra',
                    'currency' => 'AUD', 'native' => 'Australia', 'emoji' => '🇦🇺', 'emoji_u' => 'U+1F1E6 U+1F1FA',
                ]);
            $zone = $this->create(new TaxZone, ['name' => 'Australia', 'zone_type' => 'country', 'price_display' => 'tax_exclusive', 'active' => true, 'default' => true]);
            $this->create(new TaxZoneCountry, ['tax_zone_id' => $zone->getKey(), 'country_id' => $country->getKey()]);
        }

        $rate = TaxRate::query()->where('tax_zone_id', $zone->getKey())->orderBy('id')->first()
            ?? $this->create(new TaxRate, ['tax_zone_id' => $zone->getKey(), 'name' => 'GST', 'priority' => 1]);

        if (! TaxRateAmount::query()->where('tax_rate_id', $rate->getKey())->where('tax_class_id', $class->getKey())->exists()) {
            $this->create(new TaxRateAmount, ['tax_rate_id' => $rate->getKey(), 'tax_class_id' => $class->getKey(), 'percentage' => 10]);
        }
    }

    /**
     * @template T of Model
     *
     * @param  T  $record
     * @param  array<string, mixed>  $attributes
     * @return T
     */
    private function create(Model $record, array $attributes): Model
    {
        $record->forceFill($attributes)->save();
        AuditRow::write($record, 'created', null, [], $record->fresh()?->getRawOriginal() ?? $attributes);

        return $record;
    }
}
