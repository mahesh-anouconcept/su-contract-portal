<?php

use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\ContractEditor;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\Price;
use App\Lunar\Models\ProductVariant;
use App\Models\Contract;
use App\Models\ContractPart;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Currency;
use Lunar\Models\CustomerGroup;

/*
 * CB1 group 4, Catalogue and pricing (Figma B-07): products and prices are live data (applies now); Decoration is a rule block
 * that autosaves to the draft.
 */

beforeEach(function () {
    app(StaffRoles::class)->seedRoles();
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Bayside Schools', 'client_name' => 'Bayside Schools', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Harbour Council', 'client_name' => 'Harbour Council', 'status' => ContractStatus::Draft]);
});

function editorCatalogue(Contract $contract): Testable
{
    return Livewire::test(ContractEditor::class, ['contract' => $contract->slug])->call('goTo', 'catalogue');
}

function editorCatalogueStaff(array $extra = []): Staff
{
    return builderStaff(['ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice', ...$extra]);
}

function editorSellVariant(Contract $contract, string $name, string $sku, ?int $cents = null): array
{
    return inContract($contract, function () use ($name, $sku, $cents) {
        $productId = builderProduct($name);
        $variant = ProductVariant::factory()->create(['product_id' => $productId, 'sku' => $sku]);
        catalogueSelection($variant);

        if ($cents !== null) {
            $currency = Currency::query()->where('code', 'AUD')->firstOr(fn () => Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2]));
            cataloguePrice($variant->id, CustomerGroup::query()->sole()->id, $currency->id, $cents);
        }

        return [$productId, $variant->id];
    });
}

function editorPriceOf(Contract $contract, int $variantId): ?int
{
    $raw = inContract($contract, fn () => Price::query()->where('priceable_id', $variantId)->first()?->getRawOriginal('price'));

    return $raw === null ? null : (int) $raw;
}

it('shows the products, the decoration and the blocks to come, with no link to the old editor and none of another contract', function () {
    signedIn(editorCatalogueStaff());
    editorSellVariant($this->a, 'Polo shirt', 'POLO-1', 4200);
    editorSellVariant($this->b, 'Harbour parka', 'PARKA-1', 9900);

    editorCatalogue($this->a)->assertSeeHtml('data-test="products-card"')->assertSee('Polo shirt')->assertSee('POLO-1')->assertSee('Decoration')->assertSeeHtml('data-test="more-blocks"')
        ->assertSee('Quantity rules')->assertSee('Back: People')->assertSee('Next: Ordering')->assertDontSee('Open the catalogue')->assertDontSee('Open the current editor')->assertDontSee('Harbour parka');
});

it('applies typed prices together with one reason, and refuses a missing reason or a bad price', function () {
    signedIn(editorCatalogueStaff());
    [, $variant] = editorSellVariant($this->a, 'Polo shirt', 'POLO-1', 4200);

    $page = editorCatalogue($this->a)->call('stageProductPrice', $variant, '84.00')->assertSee('Apply 1 price change');
    $page->call('applyPriceChanges')->assertHasErrors('priceReason');
    expect(editorPriceOf($this->a, $variant))->toBe(4200);

    $page->call('stageProductPrice', $variant, 'abc')->assertSet('priceErrors.'.$variant, fn ($message) => $message !== '');
    $page->set('priceReason', 'Agreed in the 2027 price review')->call('applyPriceChanges')->assertHasErrors('priceReason');
    expect(editorPriceOf($this->a, $variant))->toBe(4200);

    $page->call('stageProductPrice', $variant, '84.00')->set('priceReason', 'Agreed in the 2027 price review')->call('applyPriceChanges')->assertSet('priceInputs', []);
    expect(editorPriceOf($this->a, $variant))->toBe(8400);
});

it('adds a product inline and stops selling a variant', function () {
    signedIn(editorCatalogueStaff());
    [$outside] = inContract($this->b, fn () => [builderProduct('Harbour parka')]);
    $variant = inContract($this->b, fn () => ProductVariant::factory()->create(['product_id' => $outside, 'sku' => 'PARKA-1'])->id);
    [$soldProduct] = editorSellVariant($this->a, 'Polo shirt', 'POLO-1', 4200);

    $page = editorCatalogue($this->a)->set('productSearch', 'PARKA')->assertSee('Harbour parka');
    $page->call('removeProductFromContract', $soldProduct)->assertDontSee('POLO-1');
    expect(inContract($this->a, fn () => ContractProductVariant::query()->count()))->toBe(0);

    $page->call('addProductToContract', $outside)->assertSee('PARKA-1');
    expect(inContract($this->a, fn () => ContractProductVariant::query()->where('product_variant_id', $variant)->exists()))->toBeTrue();
});

it('refuses another contract’s variant by id and staff without the price or product permission', function () {
    signedIn(editorCatalogueStaff());
    [$foreignProduct, $foreign] = editorSellVariant($this->b, 'Harbour parka', 'PARKA-1', 9900);
    editorCatalogue($this->a)->call('stageProductPrice', $foreign, '1.00')->assertNotFound();
    editorCatalogue($this->a)->call('removeProductFromContract', $foreignProduct)->assertNotFound();
    expect(editorPriceOf($this->b, $foreign))->toBe(9900);

    [$mineProduct, $mine] = editorSellVariant($this->a, 'Polo shirt', 'POLO-1', 4200);
    $this->flushSession();
    signedIn(builderStaff(['ViewAny:ContractCatalogue']));
    editorCatalogue($this->a)->call('stageProductPrice', $mine, '1.00')->assertForbidden();
    editorCatalogue($this->a)->call('removeProductFromContract', $mineProduct)->assertForbidden();
    expect(editorPriceOf($this->a, $mine))->toBe(4200);
});

it('autosaves decoration to the draft and refuses a decoration that is not in the list', function () {
    signedIn(editorCatalogueStaff());
    [$product] = editorSellVariant($this->a, 'Polo shirt', 'POLO-1', 4200);

    $page = editorCatalogue($this->a)->set('data.decoration.decorations', [['key' => '', 'name' => 'School logo', 'position' => 'left_chest', 'method' => 'embroidery', 'artwork_ref' => 'BS-LOGO-01']])
        ->set('data.decoration.applies', [['product_id' => $product, 'decoration' => 'School logo', 'mandatory' => true, 'price_cents' => 0]])->assertSet('status.decoration.state', 'saved')
        ->assertSee('School logo')->assertSee('Left chest')->assertSee('BS-LOGO-01');
    $block = collect(ContractPart::query()->where('part', 'products_prices')->firstOrFail()->blocks)->firstWhere('type', 'decoration');
    expect($block['data']['applies'][0]['mandatory'])->toBeTrue();

    $page->set('data.decoration.applies', [['product_id' => $product, 'decoration' => 'Unknown', 'mandatory' => true, 'price_cents' => 0]])->assertSet('status.decoration.state', 'not_saved');
});

it('sets one price for every size of a product, and shows Varies when the sizes differ', function () {
    signedIn(editorCatalogueStaff());
    [$product, $small] = editorSellVariant($this->a, 'Polo shirt', 'POLO-S', 4200);
    $large = inContract($this->a, fn () => ProductVariant::factory()->create(['product_id' => $product, 'sku' => 'POLO-L'])->id);
    inContract($this->a, fn () => catalogueSelection(ProductVariant::query()->findOrFail($large)));

    $page = editorCatalogue($this->a)->call('stageProductRowPrice', $product, '50.00')->assertSee('Apply 1 price change');
    $page->set('priceReason', 'Agreed in the 2027 price review')->call('applyPriceChanges');
    expect(editorPriceOf($this->a, $small))->toBe(5000)->and(editorPriceOf($this->a, $large))->toBe(5000);

    $page->call('stageProductPrice', $small, '60.00')->set('priceReason', 'Small sizes rise')->call('applyPriceChanges');
    expect(editorPriceOf($this->a, $small))->toBe(6000)->and(editorPriceOf($this->a, $large))->toBe(5000);
    $page->assertSeeHtml('data-test="varies-'.$product.'"')->call('toggleProductRow', $product)->assertSeeHtml('data-variant="'.$large.'"');
});

it('lists this contract’s price changes, newest first, with the reason and who, and none of another contract', function () {
    signedIn(editorCatalogueStaff());
    [$product, $mine] = editorSellVariant($this->a, 'Polo shirt', 'POLO-1', 4200);
    [, $other] = editorSellVariant($this->b, 'Harbour parka', 'PARKA-1', 9900);

    $page = editorCatalogue($this->a)->call('stageProductPrice', $mine, '45.00')->set('priceReason', 'First rise')->call('applyPriceChanges')
        ->call('stageProductPrice', $mine, '48.00')->set('priceReason', 'Second rise')->call('applyPriceChanges')->call('togglePriceHistory');
    $page->assertSeeHtml('data-test="price-history"')->assertSeeInOrder(['Second rise', 'First rise'])->assertSee('$45.00 → $48.00')->assertDontSee('Harbour parka');

    editorCatalogue($this->b)->call('togglePriceHistory')->assertDontSee('Second rise')->assertDontSee('Polo shirt');

    $this->flushSession();
    signedIn(builderStaff());
    editorCatalogue($this->a)->call('togglePriceHistory')->assertForbidden();
});

it('adds a decoration on a product from the inline row, writes the saved block, and the table reads it', function () {
    signedIn(editorCatalogueStaff());
    $product = inContract($this->a, fn () => builderProduct('Chef jacket'));

    $page = editorCatalogue($this->a)->assertSee('No decoration on any product yet')->assertSeeHtml('data-test="add-decoration-row"')
        ->set('newDecoration', ['product_id' => $product, 'name' => 'School logo', 'position' => 'back', 'artwork' => 'BS-01'])->call('addDecorationRow')
        ->assertSet('status.decoration.state', 'saved')->assertDontSee('No decoration on any product yet')->assertSee('School logo')->assertSee('Chef jacket')->assertSee('Back');

    $block = collect(ContractPart::query()->where('part', 'products_prices')->firstOrFail()->blocks)->firstWhere('type', 'decoration');
    expect($block['data']['applies'][0]['product_id'])->toBe($product)->and($block['data']['decorations'][0]['position'])->toBe('back');

    $page->set('newDecoration', ['product_id' => null, 'name' => '', 'position' => 'back', 'artwork' => ''])->call('addDecorationRow')->assertSet('decorationErrors.name', 'Type the decoration, for example Company logo.');
    expect(count(collect(ContractPart::query()->where('part', 'products_prices')->firstOrFail()->blocks)->firstWhere('type', 'decoration')['data']['applies']))->toBe(1);
});

it('refuses an inline decoration on another contract’s product', function () {
    signedIn(editorCatalogueStaff());
    $theirs = inContract($this->b, fn () => builderProduct('Their jacket'));

    editorCatalogue($this->a)->set('newDecoration', ['product_id' => $theirs, 'name' => 'Logo', 'position' => 'back', 'artwork' => ''])->call('addDecorationRow')->assertSet('decorationErrors.product_id', 'Choose a product.');
});

it('draws the inputs again with the saved price when typed prices are discarded', function () {
    signedIn(editorCatalogueStaff());
    [, $variant] = editorSellVariant($this->a, 'Polo shirt', 'POLO-2', 4200);

    $page = editorCatalogue($this->a)->call('stageProductPrice', $variant, '55.00')->assertSet('priceEpoch', 0);
    expect($page->html())->toContain('value="55.00"');

    $page->call('discardPriceChanges')->assertSet('priceEpoch', 1)->assertSet('priceInputs', []);
    expect($page->html())->not->toContain('value="55.00"')->toContain('price-')->toContain('-1"');
});
