<?php

use App\Filament\Staff\Pages\ContractCatalogue;
use App\Filament\Staff\Resources\Products\Pages\CreateProduct;
use App\Filament\Staff\Resources\Products\Pages\EditProduct;
use App\Filament\Staff\Resources\Products\Pages\ListProducts;
use App\Filament\Staff\Resources\Products\RelationManagers\ImagesRelationManager;
use App\Filament\Staff\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\Media;
use App\Lunar\Models\Price;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Models\StockMovement;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Models\Contract;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\ProductType;
use Lunar\Models\TaxClass;

/**
 * Submits a button straight to the server the way a crafted Livewire request would, even when the
 * screen hides it, and asserts the server refused to mount it, so its code never ran.
 */
function forceAction(Testable $component, string $name, ?Model $record = null, array $data = []): void
{
    $component->call('mountAction', $name, [], $record === null ? [] : ['table' => true, 'recordKey' => (string) $record->getKey()]);
    expect($component->instance()->mountedActions)->toBe([]);
    $component->set('mountedActions.0.data', $data)->call('callMountedAction');
}

beforeEach(function () {
    Language::factory()->create(['code' => 'en', 'default' => true]);
    Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2, 'default' => true]);
    TaxClass::factory()->create(['default' => true]);
    $this->type = ProductType::factory()->create();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    Storage::fake('local');
});

it('opens each catalogue screen only with its permission, and keeps Lunar\'s own screens locked', function (string $path, array $permissions) {
    $product = Product::factory()->create();
    $path = str_replace('{id}', (string) $product->id, $path);
    $path = str_replace('{slug}', Contract::factory()->create()->slug, $path);

    signedIn(staffWith($permissions));
    $this->get($path)->assertOk();

    $this->flushSession();
    signedIn(staffWith(['Update:ProductStock', 'ViewAny:Role']));
    $this->get($path)->assertForbidden();

    $this->flushSession();
    signedIn(staffMember());
    $this->get($path)->assertForbidden();
})->with([
    'product list' => ['/admin/catalogue-products', ['ViewAny:Product']],
    'new product' => ['/admin/catalogue-products/create', ['ViewAny:Product', 'Create:Product']],
    'edit product' => ['/admin/catalogue-products/{id}/edit', ['ViewAny:Product', 'Update:Product']],
    'contract catalogue' => ['/admin/contracts/{slug}/products', ['ViewAny:ContractCatalogue']],
]);

it('keeps every other Lunar resource locked for a super admin, with the catalogue screens open', function () {
    signedIn(superAdmin());

    $open = ['pages.dashboard', 'resources.staff.index', 'resources.roles.index', 'resources.roles.create', 'resources.roles.edit',
        'resources.catalogue-products.index', 'resources.catalogue-products.create', 'resources.catalogue-products.edit', 'pages.contract-catalogue',
        'pages.contracts', 'pages.contract-new', 'pages.contract-builder', 'pages.contract-editor', 'pages.contract-setup', 'pages.contract-hub', 'pages.contract-hub-old', 'pages.contract-hub-bare', 'pages.old.accounts', 'pages.old.people-addresses', 'pages.old.delivery-addresses', 'pages.old.allowances-setup', 'pages.old.allowances-people', 'pages.old.contract-emails', 'pages.old.contract-versions', 'pages.old.contract-catalogue', 'pages.old.contract-branding', 'pages.contract-versions', 'pages.delivery-addresses', 'pages.accounts', 'pages.sizes-and-options', 'pages.allowances.setup', 'pages.allowances.people',
        'pages.allowances.requests', 'pages.people-addresses', 'pages.contract-branding', 'pages.order-approvals', 'pages.integrations', 'pages.contract-emails', 'pages.recycle-bin', 'pages.settings',
        'pages.staff-contract-access', 'pages.order-desk', 'pages.order-desk-record', 'pages.order-packing-slip', 'pages.order-packing-slip-batch', 'pages.order-batch-record', 'pages.dispatch', 'pages.people-directory', 'pages.person-record', 'pages.acting-session-record', 'pages.invoice-record', 'pages.return-record', 'pages.old.order-desk-order', 'pages.old.order-desk-bulk', 'pages.old.order-desk-packing-slip', 'pages.old.invoices-record', 'pages.old.returns-desk-return', 'pages.old.people-directory-person', 'pages.old.people-directory-acting-session', 'pages.old.sizes-and-options', 'pages.sizes-and-options', 'pages.invoices', 'pages.invoices.record', 'pages.business-details', 'pages.reports', 'pages.contract-overview', 'pages.activity', 'pages.returns-desk', 'pages.returns-desk.return',
        'auth.multi-factor-authentication.set-up-required', 'auth.logout', 'auth.login', 'auth.login-old', 'auth.signed-out', 'auth.password-reset.request', 'auth.password-reset.reset'];
    $locked = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => in_array('GET', $route->methods(), true)
        && str_starts_with((string) $route->getName(), 'filament.lunar.')
        && ! in_array(substr((string) $route->getName(), strlen('filament.lunar.')), $open, true));

    expect($locked->count())->toBeGreaterThan(10);

    foreach ($locked as $route) {
        $url = '/'.preg_replace('/\{[^}]+\??\}/', '1', $route->uri());
        expect($this->get($url)->getStatusCode())->toBe(403, $url);
    }

    $html = $this->get('/admin/catalogue-products')->assertOk()->getContent();
    expect($html)->toContain('data-test="products-tabs"')->not->toContain('/admin/orders');
});

it('creates, edits and archives a product from the screens, audited', function () {
    signedIn(staffWith(['ViewAny:Product', 'Create:Product', 'Update:Product', 'Delete:Product']));

    Livewire::test(CreateProduct::class)
        ->fillForm(['name' => 'Work boot', 'description' => 'Steel cap', 'status' => 'draft', 'product_type_id' => $this->type->id])
        ->call('create')->assertHasNoFormErrors();
    $product = Product::query()->sole();
    expect($product->translateAttribute('name'))->toBe('Work boot');

    Livewire::test(EditProduct::class, ['record' => $product->getRouteKey()])
        ->assertFormSet(['name' => 'Work boot', 'status' => 'draft'])
        ->fillForm(['name' => 'Work boot v2', 'status' => 'published'])
        ->call('save')->assertHasNoFormErrors();
    expect($product->fresh()->translateAttribute('name'))->toBe('Work boot v2')->and($product->fresh()->status)->toBe('published');

    Livewire::test(CreateProduct::class)->fillForm(['name' => '', 'status' => 'draft'])->call('create')->assertHasFormErrors(['name' => 'required']);

    Livewire::test(ListProducts::class)->assertCanSeeTableRecords([$product])->callTableAction('archive', $product);
    expect(Product::query()->count())->toBe(0)->and(DB::table('audits')->where('auditable_type', 'product')->pluck('event')->all())->toBe(['created', 'updated', 'deleted']);
});

it('hides and refuses product buttons from staff who lack that permission', function () {
    $product = Product::factory()->create();
    $viewer = signedIn(staffWith(['ViewAny:Product']));

    Livewire::test(ListProducts::class)->assertTableActionHidden('archive', $product)->assertActionHidden('create');
    assertTableActionRefused(ListProducts::class, 'archive', $product);
    expect(Product::query()->count())->toBe(1);

    signedIn(staffWith(['ViewAny:Product', 'Update:Product']));
    Livewire::test(CreateProduct::class)->assertForbidden();
});

it('manages variants and stock from the product screen, and refuses without the permissions', function () {
    $product = Product::factory()->create();
    signedIn(staffWith(['ViewAny:Product', 'Update:Product', 'ViewAny:ProductVariant', 'Create:ProductVariant', 'Update:ProductVariant', 'Delete:ProductVariant', 'Update:ProductStock']));
    $manager = fn () => Livewire::test(VariantsRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class]);

    $manager()->callAction(TestAction::make('create')->table(), ['sku' => 'BOOT-9'])->assertHasNoFormErrors();
    $variant = ProductVariant::query()->sole();
    $manager()->callAction(TestAction::make('edit')->table($variant), ['sku' => 'BOOT-10'])->assertHasNoFormErrors()
        ->callAction(TestAction::make('setStock')->table($variant), ['quantity' => 12, 'reason' => 'First count'])->assertHasNoFormErrors();
    expect($variant->fresh()->sku)->toBe('BOOT-10')->and($variant->fresh()->stock)->toBe(12)->and(StockMovement::query()->sole()->reason)->toBe('First count');

    $manager()->callAction(TestAction::make('setStock')->table($variant), ['quantity' => 5, 'reason' => 'x'])->assertHasActionErrors(['reason']);
    $manager()->callAction(TestAction::make('archive')->table($variant));
    expect(ProductVariant::query()->count())->toBe(0);

    $variant2 = ProductVariant::factory()->for($product, 'product')->create(['sku' => 'KEEP'])->refresh();
    signedIn(staffWith(['ViewAny:Product', 'ViewAny:ProductVariant']));
    $manager()->assertActionHidden(TestAction::make('create')->table())->assertActionHidden(TestAction::make('setStock')->table($variant2))->assertActionHidden(TestAction::make('edit')->table($variant2));
    forceAction($manager(), 'archive', $variant2);
    forceAction($manager(), 'setStock', $variant2, ['quantity' => 99, 'reason' => 'Crafted']);
    forceAction($manager(), 'edit', $variant2, ['sku' => 'CRAFTED']);
    expect(ProductVariant::query()->count())->toBe(1)->and(StockMovement::query()->count())->toBe(1)->and($variant2->fresh()->sku)->toBe('KEEP');

    signedIn(staffWith(['ViewAny:Product']));
    expect(VariantsRelationManager::canViewForRecord($product, EditProduct::class))->toBeFalse();
});

it('uploads, reorders and deletes images from the product screen, and refuses a bad file', function () {
    $product = Product::factory()->create();
    signedIn(staffWith(['ViewAny:Product', 'ViewAny:ProductImage', 'Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage']));
    $manager = fn () => Livewire::test(ImagesRelationManager::class, ['ownerRecord' => $product, 'pageClass' => EditProduct::class]);

    $manager()->callAction(TestAction::make('upload')->table(), ['file' => UploadedFile::fake()->image('one.png')]);
    $manager()->callAction(TestAction::make('upload')->table(), ['file' => UploadedFile::fake()->image('two.jpg')]);
    [$one, $two] = Media::query()->orderBy('order_column')->get()->all();
    expect([$one->name, $two->name])->toBe(['one', 'two']);

    $manager()->callAction(TestAction::make('moveDown')->table($one));
    expect(Media::query()->orderBy('order_column')->pluck('name')->all())->toBe(['two', 'one']);
    $manager()->callAction(TestAction::make('delete')->table($two));
    expect(Media::query()->pluck('name')->all())->toBe(['one']);

    $manager()->callAction(TestAction::make('upload')->table(), ['file' => UploadedFile::fake()->create('shell.php', 1, 'application/x-php')]);
    expect(Media::query()->count())->toBe(1);

    signedIn(staffWith(['ViewAny:Product', 'ViewAny:ProductImage']));
    $manager()->assertActionHidden(TestAction::make('upload')->table())->assertActionHidden(TestAction::make('moveUp')->table($one));
    forceAction($manager(), 'delete', $one);
    forceAction($manager(), 'moveUp', $one);
    expect(Media::query()->count())->toBe(1);
});

it('shows a contract\'s catalogue and changes products, variants and prices with before and after, audited', function () {
    $contracts = Contract::factory()->count(2)->create();
    $product = Product::factory()->create(['status' => 'published']);
    $variant = ProductVariant::factory()->for($product, 'product')->create(['sku' => 'POLO-1'])->refresh();
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice']));

    $page = Livewire::test(ContractCatalogue::class)->fillForm(['contractId' => $contracts[0]->id])
        ->callAction('addProducts', ['products' => [$product->id]])
        ->assertCanSeeTableRecords([$variant])->assertSee('Pending addition')
        ->call('stagePrice', $variant->id, '12.50');
    expect(app(ContractCatalogueWrites::class)->currentPrice($contracts[0], $variant))->toBeNull();

    $page->callAction('saveChanges', ['reason' => 'Contract signed'])
        ->call('stagePrice', $variant->id, '13')
        ->callAction('saveChanges', ['reason' => 'Review'])->assertNotified('Catalogue changes saved')
        ->call('stagePrice', $variant->id, '12.345')->assertHasErrors('price.'.$variant->id);

    expect(app(ContractCatalogueWrites::class)->currentPrice($contracts[0], $variant))->toBe(1300)
        ->and(app(ContractCatalogueWrites::class)->currentPrice($contracts[1], $variant))->toBeNull()
        ->and(DB::table('audits')->where('auditable_type', 'price')->pluck('tags')->all())->toBe(['reason: Contract signed', 'reason: Review']);
});

it('refuses contract catalogue buttons without the matching permission and never touches another contract', function () {
    $contracts = Contract::factory()->count(2)->create();
    $product = Product::factory()->create(['status' => 'published']);
    $variant = ProductVariant::factory()->for($product, 'product')->create()->refresh();
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice']));
    app(ContractCatalogueWrites::class)->setProducts($contracts[1], [$product->id]);
    app(ContractCatalogueWrites::class)->setVariants($contracts[1], $product, [$variant->id]);
    app(ContractCatalogueWrites::class)->setPrice($contracts[1], $variant, 900, 'Theirs');

    signedIn(staffWith(['ViewAny:ContractCatalogue']));
    $page = Livewire::test(ContractCatalogue::class)->fillForm(['contractId' => $contracts[0]->id]);
    $page->assertActionHidden('addProducts')->assertCountTableRecords(0);
    forceAction($page, 'addProducts', data: ['products' => [$product->id]]);
    inContract($contracts[0], fn () => expect(ContractProduct::query()->count())->toBe(0));

    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractProduct']));
    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $contracts[0]->slug])
        ->callAction('addProducts', ['products' => [$product->id]])
        ->callAction('saveChanges', ['reason' => 'New assortment']);
    $page->assertCanSeeTableRecords([$variant])->assertActionHidden('importCsv')
        ->call('stagePrice', $variant->id, '1.00')->assertForbidden();

    inContract($contracts[0], fn () => expect(Price::query()->count())->toBe(0));
    inContract($contracts[1], fn () => expect(Price::query()->sole()->getRawOriginal('price'))->toBe(900));
});
