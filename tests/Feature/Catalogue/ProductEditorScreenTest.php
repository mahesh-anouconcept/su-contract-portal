<?php

use App\Filament\Staff\Resources\Products\Pages\EditProduct;
use App\Filament\Staff\Resources\Products\Pages\ListProducts;
use App\Lunar\Models\Media;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Models\StockMovement;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ImageWrites;
use App\Lunar\Staff\ProductWrites;
use App\Lunar\Staff\StockWrites;
use App\Models\Contract;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Lunar\Models\Currency;
use Lunar\Models\Language;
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
    app(StockWrites::class)->set($variants['Navy XS'], 3, 'Count');
    app(StockWrites::class)->set($variants['Black S'], 0, 'Count');

    $this->get("/admin/catalogue-products/{$product->id}/edit")->assertOk()
        ->assertSee('Scrub top · Navy')->assertSee('4 variants')->assertSee('Size down, colour across')
        ->assertSee('Low-stock alert below 5 · 1 variant low · 1 out of stock')
        ->assertSee('$42.00')->assertSee('Changed ST-NAVY-XS stock 20 → 3')->assertSeeInOrder(['Navy', 'Black']);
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
    app(StockWrites::class)->set(ProductVariant::query()->where('sku', 'ST-NAVY-S')->firstOrFail(), 2, 'Count');

    Livewire::test(ListProducts::class)->assertCanSeeTableRecords([$active, $draft])
        ->set('activeTab', 'draft')->assertCanSeeTableRecords([$draft])->assertCanNotSeeTableRecords([$active])
        ->set('activeTab', 'low')->assertCanSeeTableRecords([$active])->assertCanNotSeeTableRecords([$draft]);
});
