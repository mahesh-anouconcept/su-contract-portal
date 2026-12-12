<?php

use App\Filament\Staff\Pages\ContractCatalogue;
use App\Lunar\Catalogue;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Price;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Storefront;
use App\Models\Audit;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Lunar\FieldTypes\Number;
use Lunar\Models\Currency;
use Lunar\Models\Language;

beforeEach(function () {
    usePanel('lunar');
});

function gridVariant(string $sku, ?int $base = null, ?Product $product = null): ProductVariant
{
    Language::query()->firstOr(fn () => Language::factory()->create(['code' => 'en', 'default' => true]));

    return ProductVariant::factory()->for($product ?? Product::factory()->create(['status' => 'published']), 'product')
        ->create(['sku' => $sku, 'attribute_data' => $base === null ? [] : ['base_price_cents' => new Number($base)]]);
}

function gridPrice(Contract $contract, ProductVariant $variant, int $cents): void
{
    $currency = Currency::query()->where('code', 'AUD')->firstOr(fn () => Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2]));

    inContract($contract, function () use ($variant, $currency, $cents) {
        $group = CustomerGroup::query()->sole();
        catalogueSelection($variant);
        cataloguePrice($variant->id, $group->id, $currency->id, $cents);
    });
}

function gridCsv(Contract $contract, string $sku, string $price): string
{
    return "contract_id,sku,contract_price\n{$contract->id},{$sku},{$price}\n";
}

it('opens the first accessible non-archived contract alphabetically', function () {
    $later = Contract::factory()->create(['name' => 'Zulu']);
    $first = Contract::factory()->create(['name' => 'Bravo']);
    $archived = Contract::factory()->archived()->create(['name' => 'Able']);
    Contract::factory()->create(['name' => 'Alpha']);
    $variant = gridVariant('FIRST-AVAILABLE');
    gridPrice($first, $variant, 1200);
    signedIn(limitedStaff(['ViewAny:ContractCatalogue'], [$later, $first, $archived]));

    Livewire::test(ContractCatalogue::class)
        ->assertSet('contractId', $first->id)
        ->assertFormSet(['contractId' => $first->id])
        ->assertCanSeeTableRecords([$variant]);

    expect(app(ContractContext::class)->has())->toBeFalse();
});

it('opens the accessible contract specified in the URL', function () {
    $first = Contract::factory()->create(['name' => 'Alpha']);
    $linked = Contract::factory()->create(['name' => 'Bravo']);
    $variant = gridVariant('LINKED');
    gridPrice($linked, $variant, 1200);
    signedIn(limitedStaff(['ViewAny:ContractCatalogue'], [$first, $linked]));

    Livewire::withQueryParams(['contract' => $linked->slug])->test(ContractCatalogue::class)
        ->assertSet('contractId', $linked->id)
        ->assertFormSet(['contractId' => $linked->id])
        ->assertCanSeeTableRecords([$variant]);
});

it('leaves the selection empty when staff have no accessible contract', function () {
    Contract::factory()->create();
    signedIn(limitedStaff(['ViewAny:ContractCatalogue']));

    Livewire::test(ContractCatalogue::class)
        ->assertSet('contractId', null)
        ->assertActionHidden('exportCsv');
});

it('rejects a direct Livewire update to locked pending rows', function () {
    $contract = Contract::factory()->create();
    $variant = gridVariant('LOCKED-ROW');
    gridPrice($contract, $variant, 1200);
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractPrice']));
    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug]);

    expect(fn () => $page->set('pendingRows', [
        $variant->id => ['wasSold' => true, 'before' => 1200, 'sell' => true, 'price' => 1],
    ]))->toThrow(CannotUpdateLockedPropertyException::class);

    $page->assertSet('pendingRows', []);
    inContract($contract, fn () => expect(app(Catalogue::class)->unitPrice($variant->id))->toBe(1200));
});

it('leaves the page empty without rendering foreign rows when the Livewire contract ID is changed', function () {
    [$own, $other] = Contract::factory()->count(2)->create()->all();
    $ownVariant = gridVariant('VISIBLE-SKU');
    $foreign = gridVariant('FOREIGN-SKU');
    gridPrice($own, $ownVariant, 1200);
    gridPrice($other, $foreign, 3500);
    signedIn(limitedStaff(['ViewAny:ContractCatalogue'], [$own]));

    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $own->slug])
        ->assertCanSeeTableRecords([$ownVariant]);

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $page->set('contractId', $other->id)->assertOk()->assertSet('contractId', null)->assertDontSee($foreign->sku);
        expect($page->instance()->contract())->toBeNull();
        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
    } finally {
        DB::disableQueryLog();
    }

    expect($queries)->not->toContain((new ProductVariant)->getTable(), (new ContractProductVariant)->getTable());
});

it('shows the first product image and uses a placeholder for products without media', function () {
    $contract = Contract::factory()->create();
    $pictured = gridVariant('WITH-IMAGE');
    $unpictured = gridVariant('WITHOUT-IMAGE');
    gridPrice($contract, $pictured, 1200);
    gridPrice($contract, $unpictured, 1200);
    signedIn(staffWith(['ViewAny:ContractCatalogue']));
    $this->freezeTime();
    Storage::fake('local')->buildTemporaryUrlsUsing(
        fn (string $path, DateTimeInterface $expiration): string => URL::temporarySignedRoute('storage.local', $expiration, ['path' => $path], absolute: false),
    );
    $product = Product::query()->findOrFail($pictured->product_id);
    $first = $product->addMedia(public_path('images/brand/icon.png'))->preservingOriginal()->toMediaCollection('images', 'local');
    $second = $product->addMedia(public_path('images/brand/logo.png'))->preservingOriginal()->toMediaCollection('images', 'local');
    $thumbnail = $first->refresh()->getTemporaryUrl(now()->addMinutes(10), 'small');

    Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug])
        ->assertSee($thumbnail)
        ->assertDontSee($second->getPathRelativeToRoot('small'))
        ->assertSeeHtml('data-product-image-placeholder')
        ->assertSeeText('—')
        ->assertDontSeeText('Not set');

    $this->get($thumbnail)->assertOk();
    $this->get(strtok($thumbnail, '?'))->assertForbidden();
});

it('shows the base and contract price and applies an inline edit with an audited reason only on Save', function () {
    $contract = Contract::factory()->create();
    $variant = gridVariant('POLO-1', 2000);
    gridPrice($contract, $variant, 1200);
    $staff = signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractPrice']));

    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug])
        ->assertCanSeeTableRecords([$variant])->assertSee('$20.00')
        ->call('stagePrice', $variant->id, '13.25')
        ->assertHasNoErrors()->assertSee('Pending');
    inContract($contract, fn () => expect(app(Catalogue::class)->unitPrice($variant->id))->toBe(1200));

    $page->callAction('saveChanges', ['reason' => ''])->assertHasActionErrors(['reason' => 'required']);
    $page->fillForm(['reason' => 'Annual review'])->callMountedAction()->assertNotified('Catalogue changes saved');

    inContract($contract, function () use ($variant, $staff) {
        expect(app(Catalogue::class)->unitPrice($variant->id))->toBe(1325);
        expect(app(Storefront::class)->product($variant->product_id)['variants'][0]['cents'])->toBe(1590);
        $audit = Audit::query()->where('auditable_type', 'price')->where('event', 'updated')->sole();
        expect($audit->old_values['price'])->toBe(1200)
            ->and($audit->new_values['price'])->toBe(1325)
            ->and($audit->tags)->toBe('reason: Annual review')
            ->and((int) $audit->user_id)->toBe($staff->id);
    });
});

it('stages a bulk adjustment computed from the contract price in whole cents', function (string $unit, string $amount, int $expected) {
    $contract = Contract::factory()->create();
    $variant = gridVariant('BULK', 3000);
    gridPrice($contract, $variant, 1005);
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractPrice']));

    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug])
        ->callTableBulkAction('adjustPrices', [$variant], ['unit' => $unit, 'amount' => $amount])
        ->assertHasNoErrors()->assertSee('Pending');
    inContract($contract, fn () => expect(app(Catalogue::class)->unitPrice($variant->id))->toBe(1005));

    $page->callAction('saveChanges', ['reason' => 'Bulk review'])->assertNotified('Catalogue changes saved');
    inContract($contract, fn () => expect(app(Catalogue::class)->unitPrice($variant->id))->toBe($expected));
})->with([
    'percentage up half a cent' => ['percent', '10', 1106],
    'percentage down half a cent' => ['percent', '-10', 905],
    'dollars up' => ['dollars', '2.25', 1230],
    'dollars down' => ['dollars', '-2.25', 780],
    'dollars up half a cent' => ['dollars', '0.005', 1006],
    'dollars down half a cent' => ['dollars', '-0.015', 1004],
]);

it('refuses non-positive or imprecise prices and a bulk change that would zero a row', function () {
    $contract = Contract::factory()->create();
    $variant = gridVariant('KEEP');
    gridPrice($contract, $variant, 1250);
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractPrice']));

    Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug])
        ->call('stagePrice', $variant->id, '0.00')->assertHasErrors('price.'.$variant->id)
        ->call('stagePrice', $variant->id, '12.345')->assertHasErrors('price.'.$variant->id)
        ->callTableBulkAction('adjustPrices', [$variant], ['unit' => 'dollars', 'amount' => '-12.50'])
        ->assertNotified('Prices could not be previewed')
        ->assertSet('pendingRows', []);

    inContract($contract, fn () => expect(app(Catalogue::class)->unitPrice($variant->id))->toBe(1250));
});

it('rolls back the earlier price and its audit when a later row fails to save', function () {
    $contract = Contract::factory()->create();
    $first = gridVariant('FIRST');
    $second = gridVariant('SECOND');
    gridPrice($contract, $first, 1000);
    gridPrice($contract, $second, 2000);
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractPrice']));

    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug])
        ->call('stagePrice', $first->id, '11.00')
        ->call('stagePrice', $second->id, '21.00');

    app(ContractCatalogueWrites::class)->setPrice($contract, $second, 2200, 'Concurrent correction');
    $auditCount = inContract($contract, fn () => Audit::query()->where('auditable_type', 'price')->count());

    $page->callAction('saveChanges', ['reason' => 'Batch update'])->assertNotified('Catalogue changes could not be saved');
    inContract($contract, function () use ($first, $second, $auditCount) {
        expect(app(Catalogue::class)->unitPrice($first->id))->toBe(1000)
            ->and(app(Catalogue::class)->unitPrice($second->id))->toBe(2200)
            ->and(Audit::query()->where('auditable_type', 'price')->count())->toBe($auditCount);
    });
});

it('exports the saved list and previews a CSV before saving its prices', function () {
    $contract = Contract::factory()->create();
    $variant = gridVariant('EXPORT-1', 2000);
    gridPrice($contract, $variant, 1200);
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractPrice']));

    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug])
        ->call('exportCsv')->assertFileDownloaded("contract-{$contract->id}-prices.csv", "contract_id,sku,base_price,contract_price\n{$contract->id},EXPORT-1,20.00,12.00\n");
    $page->callAction('importCsv', ['csv' => gridCsv($contract, 'EXPORT-1', '15.25')])
        ->assertHasNoErrors()->assertSee('Pending');
    inContract($contract, fn () => expect(app(Catalogue::class)->unitPrice($variant->id))->toBe(1200));

    $page->callAction('saveChanges', ['reason' => 'CSV review'])->assertNotified('Catalogue changes saved');
    inContract($contract, fn () => expect(app(Catalogue::class)->unitPrice($variant->id))->toBe(1525));
});

it('scopes table records, inline edits, CSV exports and CSV imports in both directions', function (int $side) {
    $contracts = Contract::factory()->count(2)->create();
    $variants = [gridVariant('ONLY-A'), gridVariant('ONLY-B')];
    $shared = gridVariant('SHARED');
    foreach ($contracts as $index => $contract) {
        gridPrice($contract, $variants[$index], 1000 + $index * 100);
        gridPrice($contract, $shared, 2000 + $index * 100);
    }
    $own = $contracts[$side];
    $other = $contracts[1 - $side];
    $foreign = $variants[1 - $side];
    signedIn(limitedStaff(['ViewAny:ContractCatalogue', 'Update:ContractPrice', 'Update:ContractProduct'], [$own]));

    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $own->slug])
        ->assertCanSeeTableRecords([$variants[$side], $shared])->assertCanNotSeeTableRecords([$foreign]);
    $page->call('stagePrice', $foreign->id, '99.00')->assertNotFound();

    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $own->slug])
        ->call('exportCsv')->assertFileDownloaded("contract-{$own->id}-prices.csv", "contract_id,sku,base_price,contract_price\n{$own->id},{$variants[$side]->sku},,1{$side}.00\n{$own->id},SHARED,,2{$side}.00\n");
    $page->callAction('importCsv', ['csv' => gridCsv($other, 'SHARED', '99.00')])->assertNotified('CSV could not be previewed')->unmountAction();

    foreach ([$foreign->sku, 'UNKNOWN'] as $sku) {
        $page->callAction('importCsv', ['csv' => gridCsv($own, $sku, '99.00')])
            ->assertNotified('CSV could not be previewed')->assertSet('pendingRows', [])->unmountAction();
    }

    Livewire::test(ContractCatalogue::class, ['contractSlug' => $other->slug])
        ->assertDontSee($foreign->sku)->assertActionHidden('importCsv')
        ->call('exportCsv')->assertNotFound()->assertNoFileDownloaded();
    inContract($other, fn () => expect(app(Catalogue::class)->unitPrice($shared->id))->toBe(2000 + (1 - $side) * 100));
})->with([0, 1]);

it('forbids inline price changes and hides price actions from other staff permissions', function (array $permissions) {
    $contract = Contract::factory()->create();
    $variant = gridVariant('READ-ONLY');
    gridPrice($contract, $variant, 1000);
    signedIn(staffWith(['ViewAny:ContractCatalogue', ...$permissions]));

    Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug])
        ->assertActionHidden('importCsv')
        ->call('stagePrice', $variant->id, '99.00')->assertForbidden();
    inContract($contract, fn () => expect(Price::query()->sole()->getRawOriginal('price'))->toBe(1000));
})->with(['read only' => [[]], 'can manage assortment' => [['Update:ContractProduct']], 'can edit global products' => [['Update:Product']]]);

it('refuses every client role and staff without catalogue view permission', function (string $role) {
    if ($role === 'staff') {
        signedIn(staffWith(['Update:ContractPrice']));
    } else {
        $world = clientWorld();
        actAs($world[$role]);
    }

    Livewire::test(ContractCatalogue::class)->assertForbidden();
})->with(['staff', 'owner', 'eastAdmin', 'eastUser']);

it('stages a removal separately from prices, supports undo and audits the removal on Save', function () {
    $contract = Contract::factory()->create();
    $removed = gridVariant('STOP');
    $retained = gridVariant('RETAIN');
    gridPrice($contract, $removed, 1250);
    gridPrice($contract, $retained, 3000);
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractProduct']));

    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug])
        ->callTableAction('stopSelling', $removed)->assertSee('Pending removal')
        ->callTableAction('undoChange', $removed)->assertSet('pendingRows', [])
        ->callTableAction('stopSelling', $removed)->assertSee('Pending removal');
    inContract($contract, fn () => expect(app(Catalogue::class)->unitPrice($removed->id))->toBe(1250));

    $page->callAction('saveChanges', ['reason' => 'Discontinued variant'])
        ->assertCanNotSeeTableRecords([$removed])->assertCanSeeTableRecords([$retained]);

    inContract($contract, function () use ($retained) {
        expect(app(Catalogue::class)->unitPrice($retained->id))->toBe(3000);
        $audit = Audit::query()->where('auditable_type', 'price')->where('event', 'deleted')->sole();
        expect($audit->old_values['price'])->toBe(1250)
            ->and($audit->tags)->toBe('reason: Discontinued variant');
        expect(Audit::query()->where('auditable_type', ContractProductVariant::class)
            ->where('event', 'deleted')->sole()->tags)->toBe('reason: Discontinued variant');
    });
});

it('refuses a mixed CSV without staging any of its rows and round-trips a formula-sensitive SKU safely', function () {
    $contract = Contract::factory()->create();
    $variant = gridVariant('=1+1');
    gridPrice($contract, $variant, 1200);
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractPrice']));

    $header = "contract_id,sku,base_price,contract_price\n";
    $goodRow = "{$contract->id},'=1+1,,12.00\n";
    $badRow = "{$contract->id},UNKNOWN,,99.00\n";
    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug])
        ->call('exportCsv')->assertFileDownloaded("contract-{$contract->id}-prices.csv", $header.$goodRow);

    $page->callAction('importCsv', ['csv' => $header.$goodRow.$badRow])
        ->assertNotified('CSV could not be previewed')->assertSet('pendingRows', [])->unmountAction();
    $page->callAction('importCsv', ['csv' => $header.str_replace('12.00', '16.40', $goodRow)])
        ->assertHasNoErrors()->assertSee('Pending price');

    $page->callAction('saveChanges', ['reason' => 'CSV round trip'])->assertNotified('Catalogue changes saved');
    inContract($contract, fn () => expect(app(Catalogue::class)->unitPrice($variant->id))->toBe(1640));
});

it('re-imports the downloaded CSV unchanged, including protected and Unicode SKUs', function () {
    $contract = Contract::factory()->create();
    foreach (['=1+1', "'=1+1", 'ＡPOLO', '＋POLO'] as $sku) {
        gridPrice($contract, gridVariant($sku), 1200);
    }
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractPrice']));
    $page = Livewire::test(ContractCatalogue::class, ['contractSlug' => $contract->slug])
        ->call('exportCsv');
    $expected = "contract_id,sku,base_price,contract_price\n{$contract->id},'=1+1,,12.00\n{$contract->id},''=1+1,,12.00\n{$contract->id},ＡPOLO,,12.00\n{$contract->id},'＋POLO,,12.00\n";
    $page->assertFileDownloaded("contract-{$contract->id}-prices.csv", $expected);
    $download = base64_decode($page->effects['download']['content']);

    $page->callAction('importCsv', ['csv' => $download])
        ->assertNotified('CSV preview ready')
        ->assertSet('pendingRows', [])
        ->assertActionDisabled('saveChanges');
});

it('discards staged edits when switching contracts even when they share a variant', function () {
    [$first, $second] = Contract::factory()->count(2)->create()->all();
    $variant = gridVariant('SHARED-SWITCH');
    gridPrice($first, $variant, 1000);
    gridPrice($second, $variant, 2000);
    signedIn(staffWith(['ViewAny:ContractCatalogue', 'Update:ContractPrice']));

    Livewire::test(ContractCatalogue::class, ['contractSlug' => $first->slug])
        ->call('stagePrice', $variant->id, '15.50')->assertSee('Pending price')
        ->fillForm(['contractId' => $second->id])->assertSet('pendingRows', [])
        ->assertActionDisabled('saveChanges');

    inContract($first, fn () => expect(app(Catalogue::class)->unitPrice($variant->id))->toBe(1000));
    inContract($second, fn () => expect(app(Catalogue::class)->unitPrice($variant->id))->toBe(2000));
});
