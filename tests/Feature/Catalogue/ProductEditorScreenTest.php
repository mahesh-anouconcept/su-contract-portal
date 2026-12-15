<?php

use App\Filament\Client\Pages\ProductPage;
use App\Filament\Client\Pages\Shop;
use App\Filament\Staff\Resources\Products\Pages\EditProduct;
use App\Filament\Staff\Resources\Products\Pages\ListProducts;
use App\Lunar\Models\Media;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Models\StockMovement;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ImageWrites;
use App\Lunar\Staff\OptionWrites;
use App\Lunar\Staff\PriceWrites;
use App\Lunar\Staff\ProductWrites;
use App\Lunar\Staff\StockWrites;
use App\Models\Contract;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\ProductOptionValue;
use Lunar\Models\ProductType;
use Lunar\Models\TaxClass;

beforeEach(function () {
    Language::factory()->create(['code' => 'en', 'default' => true]);
    Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2, 'default' => true]);
    TaxClass::factory()->create(['default' => true]);
    ProductType::factory()->create();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    Storage::fake('local');
});

$catalogueRole = ['ViewAny:Product', 'Update:Product', 'ViewAny:ProductVariant', 'Update:ProductVariant', 'Update:ProductStock', 'ViewAny:ProductImage', 'Create:ProductImage', 'Update:ProductImage'];

it('shows the one-page editor with the size by colour grid, options, base price and recent changes', function () {
    signedIn(superAdmin());
    ['product' => $product, 'variants' => $variants] = editorProduct('Scrub top · Navy', ['XS', 'S'], ['Navy', 'Black']);
    DB::table('lunar_product_variants')->where('product_id', $product->id)->update(['purchasable' => 'in_stock']); // only a tracked size warns when low
    app(StockWrites::class)->set($variants['Navy XS'], 3, 'Count');
    app(StockWrites::class)->set($variants['Black S'], 0, 'Count');

    $this->get("/admin/catalogue-products/{$product->id}/edit")->assertOk()
        ->assertSee('Scrub top · Navy')->assertSee('4 variants')->assertSee('Size down, colour across')
        ->assertSee('Low-stock alert below 5 · 1 variant low · 1 out of stock')
        ->assertSee('42.00')->assertSee('GST $3.82')->assertSee('Changed ST-NAVY-XS stock 20 → 3')->assertSeeInOrder(['Navy', 'Black']);
});

it('opens the editor only with the product permission, and the list likewise', function () {
    $product = signedIn(superAdmin()) && true ? editorProduct()['product'] : null;
    $this->flushSession();

    foreach (["/admin/catalogue-products/{$product->id}/edit" => 'Update:Product', '/admin/catalogue-products' => 'ViewAny:Product'] as $path => $permission) {
        signedIn(staffWith([$permission, 'ViewAny:Product']));
        $this->get($path)->assertOk();
        $this->flushSession();
        signedIn(staffWith(['Update:ProductStock']));
        $this->get($path)->assertForbidden();
        $this->flushSession();
    }
});

it('saves a stock count from the grid through the audited writer, and refuses without the permission', function () use ($catalogueRole) {
    signedIn(superAdmin());
    ['product' => $product, 'variants' => $variants] = editorProduct('Polo', ['S'], ['Teal']);
    $variant = $variants['Teal S'];

    signedIn(staffWith($catalogueRole));
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->call('setStock', $variant->id, 7)->assertNotified('Stock count saved');
    expect($variant->fresh()->stock)->toBe(7)
        ->and(StockMovement::query()->latest('id')->first()->new_quantity)->toBe(7)
        ->and(DB::table('audits')->where('auditable_type', 'product_variant')->where('auditable_id', $variant->id)->count())->toBeGreaterThan(1);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->call('setStock', $variant->id, -1)->assertNotified('Not changed');
    expect($variant->fresh()->stock)->toBe(7);

    signedIn(staffWith(['ViewAny:Product', 'Update:Product']));
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->call('setStock', $variant->id, 99)->assertNotified('Not changed');
    expect($variant->fresh()->stock)->toBe(7);
});

it('refuses a variant that belongs to another product', function () use ($catalogueRole) {
    signedIn(superAdmin());
    ['product' => $first] = editorProduct('First', ['S'], ['Navy']);
    ['variants' => $others] = editorProduct('Second', ['M'], ['Black']);
    $theirs = array_values($others)[0];

    signedIn(staffWith($catalogueRole));
    expect(fn () => Livewire::test(EditProduct::class, ['record' => $first->getRouteKey()])->call('setStock', $theirs->id, 1))->toThrow(ModelNotFoundException::class);
    expect(fn () => Livewire::test(EditProduct::class, ['record' => $first->getRouteKey()])->call('setSku', $theirs->id, 'HACK'))->toThrow(ModelNotFoundException::class);
    expect($theirs->fresh()->stock)->toBe(20)->and($theirs->fresh()->sku)->not->toBe('HACK');
});

it('changes a SKU from the grid, keeping its size and colour, and refuses a duplicate', function () use ($catalogueRole) {
    signedIn(superAdmin());
    ['product' => $product, 'variants' => $variants] = editorProduct('Polo', ['S', 'M'], ['Teal']);
    [$small, $medium] = [$variants['Teal S'], $variants['Teal M']];
    $values = $small->values()->count();

    signedIn(staffWith($catalogueRole));
    $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);
    $page->call('setSku', $small->id, 'POLO-S-NEW')->assertNotified('SKU saved');
    expect($small->fresh()->sku)->toBe('POLO-S-NEW')->and($small->fresh()->values()->count())->toBe($values);

    $page->call('setSku', $medium->id, 'POLO-S-NEW')->assertNotified('Not changed');
    expect($medium->fresh()->sku)->toBe('ST-TEAL-M');
});

it('reorders and deletes images from the gallery, and refuses without the permission', function () use ($catalogueRole) {
    signedIn(superAdmin());
    ['product' => $product] = editorProduct();
    foreach (['one', 'two'] as $name) {
        app(ImageWrites::class)->upload($product, UploadedFile::fake()->image("{$name}.png"));
    }
    [$one, $two] = Media::query()->orderBy('order_column')->get()->all();

    signedIn(staffWith($catalogueRole));
    $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);
    $page->call('reorderImages', [$two->id, $one->id])->assertNotified('Image order saved');
    expect(Media::query()->orderBy('order_column')->pluck('name')->all())->toBe(['two', 'one']);
    $page->call('deleteImage', $one->id)->assertNotified('Not changed');

    signedIn(staffWith([...$catalogueRole, 'Delete:ProductImage']));
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->call('deleteImage', $one->id)->assertNotified('Image deleted');
    expect(Media::query()->pluck('name')->all())->toBe(['two']);

    signedIn(staffWith(['ViewAny:Product', 'Update:Product']));
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->call('reorderImages', [$two->id])->assertNotified('Not changed')
        ->call('deleteImage', $two->id)->assertNotified('Not changed');
    expect(Media::query()->count())->toBe(1);
});

it('lists the contracts that sell the product only to staff who may see them', function () use ($catalogueRole) {
    signedIn(superAdmin());
    ['product' => $product, 'variants' => $variants] = editorProduct('Polo', ['S'], ['Teal']);
    [$selling, $other] = Contract::factory()->count(2)->create();
    app(ContractCatalogueWrites::class)->setProducts($selling, [$product->id]);
    app(ContractCatalogueWrites::class)->setVariants($selling, $product, [$variants['Teal S']->id]);
    app(ContractCatalogueWrites::class)->setPrice($selling, $variants['Teal S'], 3900, 'Contract price');

    $html = $this->get("/admin/catalogue-products/{$product->id}/edit")->assertOk()->assertSee('in 1 contract ')
        ->assertSee($selling->name)->assertSee('$39.00 contract price')->assertSee($other->name)->assertSee('Not in this contract')->getContent();
    expect($html)->toContain('data-test="product-contracts"');

    $this->flushSession();
    signedIn(staffWith($catalogueRole));
    $this->get("/admin/catalogue-products/{$product->id}/edit")->assertOk()->assertDontSee($selling->name)->assertDontSee('data-test="product-contracts"', false);
});

it('duplicates a product as a draft with its group, through the writer, and refuses without Create', function () {
    signedIn(superAdmin());
    ['product' => $product] = editorProduct('Polo');
    $product->collections()->sync([productGroup('Tops')->id]);

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->callAction('duplicate')->assertNotified('Draft copy created');
    $copy = Product::query()->whereKeyNot($product->id)->sole();
    expect($copy->translateAttribute('name'))->toBe('Copy of Polo')->and($copy->status)->toBe('draft')->and($copy->collections()->count())->toBe(1);

    signedIn(staffWith(['ViewAny:Product', 'Update:Product']));
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->assertActionHidden('duplicate');
    expect(Product::query()->count())->toBe(2);
});

it('sets status, adds to a group and archives chosen products from the list, one audit row each', function () {
    signedIn(superAdmin());
    $first = editorProduct('Alpha', ['S'], ['Navy'])['product'];
    $second = editorProduct('Beta', ['S'], ['Black'])['product'];
    $group = productGroup('Healthcare');

    $list = Livewire::test(ListProducts::class);
    $list->callTableBulkAction('setStatus', [$first, $second], ['status' => 'draft']);
    expect($first->fresh()->status)->toBe('draft')->and($second->fresh()->status)->toBe('draft');

    $list->callTableBulkAction('addToGroup', [$first, $second], ['group' => $group->id]);
    expect($first->fresh()->collections->pluck('id')->all())->toBe([$group->id])->and($second->fresh()->collections->pluck('id')->all())->toBe([$group->id]);
    expect(DB::table('audits')->where('auditable_type', 'product')->where('event', 'updated')->where('new_values', 'like', '%draft%')->count())->toBe(2)
        ->and(DB::table('audits')->where('auditable_type', 'product')->where('event', 'collections_changed')->count())->toBe(2);

    $list->callTableBulkAction('archive', [$first, $second]);
    expect(Product::query()->count())->toBe(0)->and(Product::onlyTrashed()->count())->toBe(2);
    Livewire::test(ListProducts::class)->set('activeTab', 'archived')->assertCanSeeTableRecords([$first, $second]);
});

it('hides and refuses bulk actions from staff without Update or Delete, and changes nothing', function () {
    signedIn(superAdmin());
    $product = editorProduct('Alpha', ['S'], ['Navy'])['product'];

    signedIn(staffWith(['ViewAny:Product']));
    $list = Livewire::test(ListProducts::class);
    $list->assertTableBulkActionHidden('setStatus')->assertTableBulkActionHidden('addToGroup')->assertTableBulkActionHidden('archive');
    $list->call('mountTableBulkAction', 'setStatus', [(string) $product->id]);
    expect($list->instance()->mountedActions)->toBe([]);
    expect($product->fresh()->status)->toBe('published');

    signedIn(staffWith(['ViewAny:Product', 'Update:Product']));
    Livewire::test(ListProducts::class)->assertTableBulkActionVisible('setStatus')->assertTableBulkActionHidden('archive');
});

it('filters the list by status and low stock, and shows the thumbnail row details', function () {
    signedIn(superAdmin());
    ['product' => $active, 'variants' => $variants] = editorProduct('Alpha', ['S'], ['Navy']);
    $draft = editorProduct('Beta', ['S'], ['Black'])['product'];
    app(ProductWrites::class)->update($draft, ['name' => 'Beta', 'description' => '', 'status' => 'draft', 'product_type_id' => $draft->product_type_id]);
    DB::table('lunar_product_variants')->where('sku', 'ST-NAVY-S')->update(['purchasable' => 'in_stock']); // only tracked sizes count as low stock
    app(StockWrites::class)->set(ProductVariant::query()->where('sku', 'ST-NAVY-S')->firstOrFail(), 2, 'Count');

    Livewire::test(ListProducts::class)->assertCanSeeTableRecords([$active, $draft])
        ->set('activeTab', 'draft')->assertCanSeeTableRecords([$draft])->assertCanNotSeeTableRecords([$active])
        ->set('activeTab', 'low')->assertCanSeeTableRecords([$active])->assertCanNotSeeTableRecords([$draft]);
});

it('sets the base price and cost from the editor through the audited writer, keeping size surcharges, and shows GST and margin', function () use ($catalogueRole) {
    signedIn(superAdmin());
    ['product' => $product, 'variants' => $variants] = editorProduct('Polo', ['S', 'XL'], ['Teal']);
    app(PriceWrites::class)->setVariantPrice($variants['Teal XL'], 4600);

    signedIn(staffWith($catalogueRole));
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertFormSet(['price' => '42.00', 'cost' => null])
        ->fillForm(['price' => '50.00', 'cost' => '18.50'])->call('save')->assertNotified('Product saved');

    expect($variants['Teal S']->fresh()->basePriceCents())->toBe(5000)
        ->and($variants['Teal XL']->fresh()->basePriceCents())->toBe(5400)
        ->and($product->fresh()->cost_cents)->toBe(1850)
        ->and(DB::table('audits')->where('auditable_type', 'product')->where('auditable_id', $product->id)->where('new_values', 'like', '%cost_cents%')->count())->toBe(1)
        ->and(DB::table('audits')->where('auditable_type', 'product_variant')->where('auditable_id', $variants['Teal S']->id)->count())->toBeGreaterThan(1);

    $html = $this->get("/admin/catalogue-products/{$product->id}/edit")->assertOk()->getContent();
    expect($html)->toContain('GST $4.55')->toContain('$31.50 per item')->toContain('63%')->toContain('Not shown to clients');
});

it('refuses a bad price or cost, and a price or cost change without the permission', function () use ($catalogueRole) {
    signedIn(superAdmin());
    ['product' => $product, 'variants' => $variants] = editorProduct('Polo', ['S'], ['Teal']);

    signedIn(staffWith($catalogueRole));
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['price' => 'abc'])->call('save')->assertNotified('Product not saved');
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->fillForm(['name' => 'Renamed polo', 'cost' => '1.234'])->call('save')->assertNotified('Product not saved');
    expect($product->fresh()->translateAttribute('name'))->toBe('Polo');
    expect($variants['Teal S']->fresh()->basePriceCents())->toBe(4200)->and($product->fresh()->cost_cents)->toBeNull();

    foreach ([['Update:Product'], ['Update:ProductVariant']] as $only) {
        signedIn(staffWith($only));
        expect(fn () => app(PriceWrites::class)->setBasePrice($product, 9900))->toThrow(AuthorizationException::class);
    }
    signedIn(staffWith(['Update:ProductVariant']));
    expect(fn () => app(PriceWrites::class)->setCost($product, 100))->toThrow(AuthorizationException::class);
    signedIn(staffWith(['Update:Product']));
    expect(fn () => app(PriceWrites::class)->setVariantPrice($variants['Teal S'], 100))->toThrow(AuthorizationException::class);
    expect(fn () => app(PriceWrites::class)->setCost($product, -1))->toThrow(ValidationException::class);
    expect($variants['Teal S']->fresh()->basePriceCents())->toBe(4200)->and($product->fresh()->cost_cents)->toBeNull();
});

it('edits one size price from the Price view, and refuses another product’s variant', function () use ($catalogueRole) {
    signedIn(superAdmin());
    ['product' => $product, 'variants' => $variants] = editorProduct('Polo', ['S', 'XL'], ['Teal']);
    ['variants' => $others] = editorProduct('Other', ['M'], ['Black']);

    signedIn(staffWith($catalogueRole));
    $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()]);
    $page->call('setVariantPrice', $variants['Teal XL']->id, '46.50')->assertNotified('Price saved');
    expect($variants['Teal XL']->fresh()->basePriceCents())->toBe(4650);
    $page->call('setVariantPrice', $variants['Teal XL']->id, '4.6.5')->assertNotified('Not changed');
    expect($variants['Teal XL']->fresh()->basePriceCents())->toBe(4650);
    expect(fn () => $page->call('setVariantPrice', array_values($others)[0]->id, '1.00'))->toThrow(ModelNotFoundException::class);
});

it('keeps the cost off every client page and out of arrays', function () {
    signedIn(superAdmin());
    $w = shopWorld();
    $product = Product::query()->findOrFail($w['topsProduct']);
    app(PriceWrites::class)->setCost($product, 1234567);

    expect($product->fresh()->toArray())->not->toHaveKey('cost_cents')->and($product->fresh()->toJson())->not->toContain('1234567');

    usePanel('portal');
    actAs($w['eastUser']);
    foreach ([Shop::class => [], ProductPage::class => ['productId' => $w['topsProduct']]] as $page => $params) {
        $html = Livewire::test($page, $params)->html();
        expect($html)->not->toContain('1234567')->not->toContain('12,345.67')->not->toContain('12345.67')->not->toContain('cost_cents');
    }
});

it('shows the groups as chips, adds and removes them through the writer, and a save keeps them', function () use ($catalogueRole) {
    signedIn(superAdmin());
    ['product' => $product] = editorProduct('Polo');
    [$tops, $scrubs] = [productGroup('Tops'), productGroup('Scrubs')];
    $product->collections()->sync([$tops->id]);

    signedIn(staffWith($catalogueRole));
    $page = Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])->assertSee('Tops')->assertSeeHtml('data-test="group-chip"');
    $page->call('addGroup', $scrubs->id)->assertNotified('Added to the group');
    expect($product->collections()->pluck('lunar_collections.id')->sort()->values()->all())->toBe([$tops->id, $scrubs->id])
        ->and(DB::table('audits')->where('auditable_type', 'product')->where('event', 'collections_changed')->count())->toBe(1);

    $page->fillForm(['name' => 'Polo renamed'])->call('save');
    expect($product->collections()->count())->toBe(2);

    $page->call('removeGroup', $tops->id)->assertNotified('Removed from the group');
    expect($product->collections()->pluck('lunar_collections.id')->all())->toBe([$scrubs->id]);

    $page->call('addGroup', 999999)->assertNotified('Not changed');
    expect($product->collections()->count())->toBe(1);

    signedIn(staffWith(['ViewAny:Product']));
    expect(fn () => app(ProductWrites::class)->setCollections($product, []))->toThrow(AuthorizationException::class);
    expect($product->collections()->count())->toBe(1);
});

it('sets a colour swatch on an option value from the editor, validated and audited, and shows it', function () use ($catalogueRole) {
    signedIn(superAdmin());
    ['product' => $product] = editorProduct('Polo', ['S'], ['Navy']);
    $value = ProductOptionValue::query()->get()->first(fn (ProductOptionValue $v): bool => $v->translate('name') === 'Navy');
    $option = $value->product_option_id;

    signedIn(staffWith([...$catalogueRole, 'Manage:ProductOptionValues', 'Create:ProductOption']));
    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->callAction(TestAction::make('editOption')->arguments(['option' => $option]), ['swatch_'.$value->id => 'zzz'])->assertNotified('Not changed');
    expect($value->fresh()->swatch_hex)->toBeNull();

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->callAction(TestAction::make('editOption')->arguments(['option' => $option]), ['swatch_'.$value->id => '#1f2a5c'])->assertNotified('Option saved');
    expect($value->fresh()->swatch_hex)->toBe('#1F2A5C')
        ->and(DB::table('audits')->where('auditable_type', 'product_option_value')->where('new_values', 'like', '%#1F2A5C%')->count())->toBe(1);

    $this->get("/admin/catalogue-products/{$product->id}/edit")->assertOk()->assertSee('background: #1F2A5C', false);

    signedIn(staffWith($catalogueRole));
    expect(fn () => app(OptionWrites::class)->setSwatch($value->id, '#000000'))->toThrow(AuthorizationException::class);
    expect($value->fresh()->swatch_hex)->toBe('#1F2A5C');
});

it('shows the Products breadcrumb and no tab bar under the page', function () {
    signedIn(superAdmin());
    ['product' => $product] = editorProduct('Scrub top · Navy');

    $this->get("/admin/catalogue-products/{$product->id}/edit")->assertOk()
        ->assertSeeInOrder(['su-breadcrumb', 'Products', 'su-breadcrumb-current', 'Scrub top · Navy'], false)
        ->assertDontSee('Variants and stock')->assertDontSee('relationManagerTabs', false);
});
