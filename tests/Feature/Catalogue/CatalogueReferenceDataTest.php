<?php

use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractCatalogue;
use App\Filament\Staff\Resources\Products\Pages\EditProduct;
use App\Filament\Staff\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\ReferenceData;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ImageWrites;
use App\Lunar\Staff\ProductWrites;
use App\Models\Contract;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\ProductType;
use Lunar\Models\TaxClass;
use Lunar\Models\TaxRate;
use Lunar\Models\TaxRateAmount;
use Lunar\Models\TaxZone;

it('provisions the reference data once, audited, and never changes what exists', function () {
    expect(Language::query()->count())->toBe(0);
    $audits = DB::table('audits')->count();

    app(ReferenceData::class)->provision();

    expect(Language::query()->sole()->code)->toBe('en')
        ->and(Language::query()->sole()->default)->toBeTrue()
        ->and(Currency::query()->sole()->code)->toBe('AUD')
        ->and(Currency::query()->sole()->default)->toBeTrue()
        ->and(ProductType::query()->count())->toBe(1)
        ->and(TaxZone::query()->sole()->default)->toBeTrue()
        ->and((float) TaxRateAmount::query()->sole()->percentage)->toBe(10.0);
    $written = DB::table('audits')->count() - $audits;
    expect($written)->toBe(9);

    app(ReferenceData::class)->provision();
    expect(DB::table('audits')->count() - $audits)->toBe($written)->and(Currency::query()->count())->toBe(1);
});

it('adds a missing tax class and rate even when a default tax zone already exists', function () {
    $zone = TaxZone::query()->create(['name' => 'Custom', 'zone_type' => 'country', 'price_display' => 'tax_exclusive', 'active' => true, 'default' => true]);

    app(ReferenceData::class)->provision();

    expect(TaxZone::query()->sole()->is($zone))->toBeTrue()
        ->and(TaxClass::query()->where('default', true)->count())->toBe(1)
        ->and(TaxRate::query()->where('tax_zone_id', $zone->id)->count())->toBe(1)
        ->and((float) TaxRateAmount::query()->sole()->percentage)->toBe(10.0);
});

it('creates a product with no urls, no channel rows and no default language', function () {
    $type = ProductType::factory()->create();
    DB::table('lunar_channels')->insert(['name' => 'Web', 'handle' => 'web', 'url' => null, 'default' => true, 'created_at' => now(), 'updated_at' => now()]);
    signedIn(staffWith(['Create:Product', 'Delete:Product']));

    $product = app(ProductWrites::class)->create(['name' => 'Polo', 'status' => 'draft', 'product_type_id' => $type->id]);
    app(ProductWrites::class)->archive($product);

    expect(Language::query()->count())->toBe(0)
        ->and(DB::table('lunar_urls')->count())->toBe(0)
        ->and(DB::table('lunar_channelables')->count())->toBe(0);
});

it('refuses a price with a clear message when AUD is missing', function () {
    $contract = Contract::factory()->create();
    $product = Product::factory()->create(['status' => 'published']);
    $variant = ProductVariant::factory()->for($product, 'product')->create()->refresh();
    signedIn(staffWith(['Update:ContractProduct', 'Update:ContractPrice']));
    app(ContractCatalogueWrites::class)->setProducts($contract, [$product->id]);
    app(ContractCatalogueWrites::class)->changeVariant($contract, $variant, true);

    expect(fn () => app(ContractCatalogueWrites::class)->setPrice($contract, $variant, 1250, 'First price'))
        ->toThrow(ValidationException::class, 'The AUD currency is missing');
});

it('leaves archived contracts out of the picker and the page', function () {
    $live = Contract::factory()->create(['name' => 'Alpha Live', 'status' => ContractStatus::Live]);
    $archived = Contract::factory()->create(['name' => 'Alpha Archived', 'status' => ContractStatus::Archived]);
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    signedIn(staffWith(['ViewAny:ContractCatalogue']));

    $page = Livewire::test(ContractCatalogue::class);
    $select = fn () => $page->instance()->form->getComponent('contractId');
    expect($select()->getSearchResults('Alpha'))->toBe([$live->id => 'Alpha Live']);

    $page->fillForm(['contractId' => $archived->id]);
    expect($page->instance()->contract())->toBeNull();

    $archivedUrl = Livewire::withQueryParams(['contract' => $archived->slug])->test(ContractCatalogue::class);
    expect($archivedUrl->instance()->contract())->toBeNull();
});

it('refuses an image whose file name does not end in an image extension', function () {
    Storage::fake('local');
    $product = Product::factory()->create();
    signedIn(staffWith(['Create:ProductImage']));

    expect(fn () => app(ImageWrites::class)->upload($product, UploadedFile::fake()->image('x.html')))->toThrow(ValidationException::class);
    expect(app(ImageWrites::class)->images($product)->count())->toBe(0);
});

it('shows the user why a variant form was refused', function () {
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $product = Product::factory()->create();
    ProductVariant::factory()->for($product, 'product')->create(['sku' => 'DUP-1']);
    signedIn(staffWith(['ViewAny:Product', 'ViewAny:ProductVariant', 'Create:ProductVariant']));

    Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class])
        ->callAction(TestAction::make('create')->table(), ['sku' => 'DUP-1'])
        ->assertNotified('Variant not added');
    expect(ProductVariant::query()->count())->toBe(1);
});
