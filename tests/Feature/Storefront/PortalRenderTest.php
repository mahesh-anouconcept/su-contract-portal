<?php

use App\Filament\Client\Pages\CartPage;
use App\Filament\Client\Pages\CheckoutPage;
use App\Filament\Client\Pages\MyOrders;
use App\Filament\Client\Pages\OrderConfirmationPage;
use App\Filament\Client\Pages\ProductPage;
use App\Filament\Client\Pages\Shop;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\OrderLine;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Storefront;
use App\Models\AllowanceGroupProduct;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\OrderReturnLine;
use App\Models\OrderStateChange;
use App\Models\Shipment;
use App\Orders\Checkout;
use App\Orders\OrderSummary;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Collection as ProductGroup;
use Lunar\Models\Currency;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;
use Lunar\Models\TaxClass;

/*
 * A realistic synthetic contract ("Bayside Schools") for looking at the client portal next to its
 * Figma frames. Set R8A_RENDER_DIR to a folder to also save each page as HTML; without it the
 * test only checks what the pages say.
 */

/**
 * Seeds the contract: purple brand, product groups, products with Size and Colour options and swatches,
 * contract prices, low and out-of-stock sizes, a person "Mia Chen · Teacher · Senior campus" and past orders.
 *
 * @return array<string, mixed>
 */
function placeBaysideOrder($buyer, $wearer, $variant, int $quantity = 1): OrderDetail
{
    stockCart($buyer, $variant, $quantity);
    actAs($buyer);

    return app(Checkout::class)->place($wearer->id, 'branch:'.$wearer->account_id, [fieldKey('cost_centre') => 'CC-1'], (string) Str::uuid());
}

function baysideWorld(): array
{
    $w = shopWorld(allowance: 5, approvals: ['mode' => 'over_allocation_only'], legacy: true);
    $w['contract']->forceFill(['brand_name' => 'Bayside Schools', 'brand_primary' => '#5B3CC4'])->save();
    $w['contract']->refresh();
    app(ContractContext::class)->set($w['contract']);
    $w['userRole']->forceFill(['name' => 'Teacher'])->save();
    $w['east']->forceFill(['name' => 'Senior campus'])->save();
    $w['eastUser']->user->forceFill(['name' => 'Mia Chen'])->save();

    $aud = Currency::query()->where('code', 'AUD')->firstOrFail();
    $taxClass = TaxClass::query()->where('default', true)->firstOrFail();
    $customerGroup = CustomerGroup::query()->sole();
    $colourOption = ProductOption::factory()->create(['name' => collect(['en' => 'Colour']), 'label' => collect(['en' => 'Colour'])]);
    $sizeOption = ProductOption::factory()->create(['name' => collect(['en' => 'Size']), 'label' => collect(['en' => 'Size'])]);
    $hexes = ['Navy' => '#242256', 'Black' => '#0E1726', 'White' => '#FFFFFF', 'Stone' => '#98A2B3', 'Teal' => '#1A9A9A'];
    $colourValue = fn (string $name): ProductOptionValue => ProductOptionValue::query()->where('product_option_id', $colourOption->id)->where('name->en', $name)->first()
        ?? tap(ProductOptionValue::factory()->create(['product_option_id' => $colourOption->id, 'name' => collect(['en' => $name])]), fn ($v) => $v->forceFill(['swatch_hex' => $hexes[$name]])->save());
    $sizeValue = fn (string $name): ProductOptionValue => ProductOptionValue::query()->where('product_option_id', $sizeOption->id)->where('name->en', $name)->first()
        ?? ProductOptionValue::factory()->create(['product_option_id' => $sizeOption->id, 'name' => collect(['en' => $name])]);
    $groups = collect(['Polos & shirts', 'Jackets', 'Pants & skirts', 'Accessories'])->mapWithKeys(fn (string $name): array => [$name => ProductGroup::factory()->create(['attribute_data' => collect(['name' => new Text($name)])])]);

    // name => [group, colours, sizes, price in cents with GST, [size => stock]]
    $catalogue = [
        'Softshell jacket · Navy' => ['Jackets', ['Navy', 'Black'], ['XS', 'S', 'M', 'L', 'XL', '2XL', '3XL'], 8250, ['2XL' => 2, '3XL' => 0], 'Water-resistant softshell with the Bayside Schools crest embroidered on the chest. Fleece lined.'],
        'Staff polo · Navy' => ['Polos & shirts', ['Navy', 'White'], ['S', 'M', 'L', 'XL'], 3950, [], 'Breathable cotton-blend polo with the school crest.'],
        'Staff polo · White' => ['Polos & shirts', ['White', 'Navy'], ['S', 'M', 'L', 'XL'], 3950, [], 'Breathable cotton-blend polo with the school crest.'],
        'Chino pant · Stone' => ['Pants & skirts', ['Stone', 'Navy'], ['8', '10', '12', '14'], 5400, [], 'Straight-leg stretch chino.'],
        'Knit vest · Navy' => ['Polos & shirts', ['Navy'], ['S', 'M', 'L'], 4600, [], 'Merino-blend knit vest.'],
        'Lanyard and ID holder' => ['Accessories', ['Navy'], ['One size'], 600, [], 'Breakaway lanyard with a clear card holder.'],
        'Sports polo · Teal' => ['Polos & shirts', ['Teal'], ['S', 'M', 'L'], 4200, [], 'Quick-dry sports polo.'],
        'Rain jacket · Navy' => ['Jackets', ['Navy'], ['S', 'M', 'L'], 7400, ['S' => 1, 'M' => 2, 'L' => 0], 'Fully taped waterproof rain jacket.'],
    ];
    $w['products'] = [];
    $w['variants'] = [];

    foreach ($catalogue as $name => [$group, $colours, $sizes, $cents, $stocks, $description]) {
        $product = Product::factory()->create(['status' => 'published', 'attribute_data' => collect([
            'name' => new TranslatedText(collect(['en' => new Text($name)])),
            'description' => new TranslatedText(collect(['en' => new Text($description)])),
        ])]);
        $groups[$group]->products()->attach($product->id);

        foreach ($colours as $colour) {
            foreach ($sizes as $size) {
                $variant = ProductVariant::factory()->for($product, 'product')->create(['sku' => 'SKU-'.Str::upper(Str::random(8)), 'tax_class_id' => $taxClass->id, 'stock' => $stocks[$size] ?? 40, 'purchasable' => 'in_stock']);
                $variant->values()->sync([$colourValue($colour)->id, $sizeValue($size)->id]);
                catalogueSelection($variant);
                cataloguePrice($variant->id, $customerGroup->id, $aud->id, (int) round($cents / 1.1));
                $w['variants'][$name][$colour.' '.$size] = $variant;
            }
        }

        $w['products'][$name] = $product;
    }

    // Only the Bayside range is for sale; the shared helper's two starter products are taken off the shelf.
    Product::query()->whereIn('id', [$w['topsProduct'], $w['capProduct']])->get()->each(fn (Product $starter) => $starter->forceFill(['status' => 'draft'])->save());
    foreach ($w['products'] as $name => $product) {
        if (! str_contains($name, 'Lanyard')) {
            (new AllowanceGroupProduct)->forceFill(['allowance_group_id' => $w['group']->id, 'product_id' => $product->id])->save();
        }
    }

    // Mia ordered a jacket in M last month.
    placeShopOrder($w['eastUser'], $w['eastUser'], $w['variants']['Softshell jacket · Navy']['Navy M'], 1);
    DB::table('lunar_order_lines')->update(['created_at' => '2026-11-21 10:00:00']);
    // That jacket order shipped with tracking and was delivered; a chino order was delivered and returned.
    $jacketOrder = OrderDetail::query()->firstOrFail();
    $chinoOrder = placeShopOrder($w['eastUser'], $w['eastUser'], $w['variants']['Chino pant · Stone']['Stone 10'], 1);
    app(ContractContext::class)->set($w['contract']);
    DB::table('order_details')->update(['created_at' => '2026-11-21 10:00:00', 'submitted_at' => '2026-11-21 10:00:00']);
    $change = fn (OrderDetail $order, string $from, string $to, string $at) => (new OrderStateChange)->forceFill(['order_id' => $order->order_id, 'from_state' => $from, 'to_state' => $to, 'actor_type' => 'system', 'actor_label' => 'ShipStation', 'created_at' => $at])->save();

    foreach ([$jacketOrder, $chinoOrder] as $order) {
        $change($order, 'approved', 'shipped', '2026-11-23 01:00:00');
        $change($order, 'shipped', 'delivered', '2026-11-25 02:12:00');
        (new Shipment)->forceFill(['order_id' => $order->order_id, 'shipstation_shipment_id' => 900 + $order->order_id, 'carrier_code' => 'Australia Post', 'tracking_number' => '33XYZ01199'.$order->order_id, 'ship_date' => '2026-11-23', 'status' => 'applied'])->save();
        forceState($order->order_id, 'delivered');
    }

    $return = (new OrderReturn)->forceFill(['order_id' => $chinoOrder->order_id, 'number' => 1, 'rma' => 'RMA-'.$chinoOrder->order_id.'-1', 'kind' => 'change_of_mind', 'reason' => 'Wrong size', 'form_token' => Str::random(32), 'requested_by_type' => 'client', 'requested_by_id' => $w['eastUser']->id, 'status' => 'completed', 'completed_at' => '2026-12-09 03:00:00']);
    $return->save();
    $chinoLine = OrderLine::query()->where('order_id', $chinoOrder->order_id)->where('line_type', 'product')->firstOrFail();
    (new OrderReturnLine)->forceFill(['order_id' => $chinoOrder->order_id, 'order_return_id' => $return->id, 'order_line_id' => $chinoLine->id, 'quantity' => 1, 'received_quantity' => 1, 'accepted_quantity' => 1, 'refunded_cents' => 5400])->save();
    app(ContractContext::class)->set($w['contract']);

    $w['chinoOrder'] = $chinoOrder;

    // The jacket is embroidered to order; returns run for 30 days.
    $parts = [...orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => true], ['mode' => 'over_allocation_only']), 'delivery' => contractParts(['branch'])['delivery']];
    $parts['products_prices'][] = ['type' => 'decoration', 'data' => ['decorations' => [['name' => 'School crest', 'position' => 'left_chest', 'method' => 'embroidery']], 'applies' => [['product_id' => $w['products']['Softshell jacket · Navy']->id, 'decoration' => 'School crest', 'mandatory' => true, 'price_cents' => 0]], 'lead_time_days' => 3, 'no_change_of_mind_returns' => true, 'employer_always_pays' => false]];
    $parts['ordering'][] = ['type' => 'custom_fields', 'data' => ['fields' => [orderField('cost_centre', required: true), orderField('purchase_order_number'), orderField('note')]]];
    $parts['returns'] = [['type' => 'returns', 'data' => ['return_days' => 30, 'reasons' => ['Wrong size', 'Faulty item']]]];
    publishContractVersion($parts, withDefaults: true, legacy: true);
    $w['contract']->refresh();
    app(ContractContext::class)->set($w['contract']);

    return $w;
}

beforeEach(function () {
    $this->w = baysideWorld();
    usePanel('portal');
    $this->visit = function (string $url) {
        app(ContractContext::class)->set($this->w['contract']);
        actAs($this->w['eastUser']);

        return $this->get($url)->assertOk();
    };
    $this->save = function (string $name, string $html): void {
        $dir = getenv('R8A_RENDER_DIR');

        if (is_string($dir) && $dir !== '') {
            file_put_contents($dir.'/'.$name.'.html', preg_replace('#https?://(su-contract-portal\.test|localhost)(:\d+)?#', 'http://localhost:8099', $html));
        }
    };
});

it('shows the shop with groups, colour dots and brand colour', function () {
    actAs($this->w['eastUser']);
    $page = $this->get(Shop::getUrl())->assertOk()->assertSee('Bayside Schools')->assertSee('Polos &amp; shirts · 4', false)->assertSee('Jackets · 2')->assertSee('Low stock');
    ($this->save)('shop', $page->getContent());
});

it('shows a product page and the cart, checkout and orders', function () {
    $jacket = $this->w['products']['Softshell jacket · Navy'];
    app(ContractContext::class)->set($this->w['contract']);
    actAs($this->w['eastUser']);
    ($this->save)('product', ($this->visit)(ProductPage::getUrl(['productId' => $jacket->id]))->getContent());

    foreach ([['Softshell jacket · Navy', 'Navy M', 1], ['Staff polo · Navy', 'Navy M', 3], ['Chino pant · Stone', 'Stone 10', 2], ['Lanyard and ID holder', 'Navy One size', 1]] as [$product, $key, $quantity]) {
        app(ContractContext::class)->set($this->w['contract']);
        stockCart($this->w['eastUser'], $this->w['variants'][$product][$key], $quantity);
    }

    app(ContractContext::class)->set($this->w['contract']);
    actAs($this->w['eastUser']);
    ($this->save)('cart', ($this->visit)(CartPage::getUrl())->getContent());
    ($this->save)('checkout', ($this->visit)(CheckoutPage::getUrl())->getContent());
    app(ContractContext::class)->set($this->w['contract']);
    actAs($this->w['eastUser']);
    Livewire::test(CheckoutPage::class)
        ->set('fields.'.fieldKey('cost_centre'), 'Senior campus – Staff')
        ->set('fields.'.fieldKey('note'), 'Please embroider “Ms Chen” on the jacket sleeve.')
        ->call('placeOrder')->assertHasNoErrors();
    app(ContractContext::class)->set($this->w['contract']);
    $order = OrderDetail::query()->latest('id')->firstOrFail();
    ($this->save)('orders', ($this->visit)(MyOrders::getUrl())->getContent());
    ($this->save)('order-new', ($this->visit)(OrderConfirmationPage::getUrl(['orderId' => $order->order_id]))->getContent());
    ($this->save)('order', ($this->visit)(OrderConfirmationPage::getUrl(['orderId' => $this->w['chinoOrder']->order_id]))->getContent());
});

describe('the product page', function () {
    it('shows the price and who pays before a size is chosen, size buttons from the options, and never a SKU', function () {
        $rain = $this->w['products']['Rain jacket · Navy'];
        $html = ($this->visit)(ProductPage::getUrl(['productId' => $rain->id]))->getContent();

        expect($html)->toContain('$74.00')->toContain('inc. GST')->toContain('Paid from your allowance')->toContain('Colour · Navy')->toContain('Choose a size')
            ->toContain('1 left')->toContain('2 left')->toContain('Out');

        foreach ($this->w['variants']['Rain jacket · Navy'] as $variant) {
            expect($html)->not->toContain($variant->sku);
        }
    });

    it('shows the same split as the engine', function () {
        $variant = $this->w['variants']['Staff polo · Navy']['Navy M'];
        $cover = app(Storefront::class)->cover($variant->id, 2);
        actAs($this->w['eastUser']);

        $page = Livewire::test(ProductPage::class, ['productId' => $variant->product_id])->call('chooseVariant', $variant->id)->call('step', 1);

        expect($cover['covered'])->toBe(2)->and($cover['pay_cents'])->toBe(0);
        $page->assertSee('Your allowance')->assertSee(OrderSummary::dollars(3950 * 2))->assertSee('You pay')->assertSee('$0.00');
    });

    it('picks the size the person ordered last and shows the contract’s returns and embroidery terms', function () {
        $html = ($this->visit)(ProductPage::getUrl(['productId' => $this->w['products']['Softshell jacket · Navy']->id]))->getContent();

        expect($html)->toContain('you ordered M in your last softshell jacket (21/11/2026)')->toContain('Embroidered to order')->toContain('adds 3 business days')->toContain('Returns: 30 days after delivery')
            ->and($html)->toMatch('/aria-pressed="true"[^>]*>\s*<span class="pt-size__name">M</');
    });

    it('ignores a colleague’s newer order of the same product when picking the size hint', function () {
        placeBaysideOrder($this->w['eastAdmin'], $this->w['eastAdmin'], $this->w['variants']['Softshell jacket · Navy']['Navy L'], 1);
        $html = ($this->visit)(ProductPage::getUrl(['productId' => $this->w['products']['Softshell jacket · Navy']->id]))->getContent();

        expect($html)->toContain('you ordered M in your last softshell jacket (21/11/2026)')->not->toContain('you ordered L');
    });

    it('does not find another contract’s product, and sees none of its orders', function () {
        $mine = $this->w;
        $other = shopWorld();
        placeShopOrder($other['eastUser'], $other['eastUser'], $other['tops'], 1);
        app(ContractContext::class)->set($mine['contract']);
        actAs($mine['eastUser']);

        expect(app(Storefront::class)->lastOrdered($other['topsProduct']))->toBeNull();
        app(ContractContext::class)->set($mine['contract']);
        $this->get(ProductPage::getUrl(['productId' => $other['topsProduct']]))->assertNotFound();
    });
});

it('runs the same number of queries for the orders list however many orders there are', function () {
    $count = function (): int {
        app(ContractContext::class)->set($this->w['contract']);
        actAs($this->w['eastUser']);
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(MyOrders::class)->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };
    $variant = $this->w['variants']['Staff polo · Navy']['Navy M'];
    placeBaysideOrder($this->w['eastUser'], $this->w['eastUser'], $variant, 1);
    $few = $count();

    foreach (range(1, 15) as $ignored) {
        placeBaysideOrder($this->w['eastUser'], $this->w['eastUser'], $variant, 1);
    }

    expect(OrderDetail::query()->count())->toBeGreaterThanOrEqual(17)->and($count())->toBe($few);
});

it('counts the products once on the shop page and sorts the most ordered first from one grouped query', function () {
    actAs($this->w['eastUser']);
    DB::enableQueryLog();
    $this->get(Shop::getUrl())->assertOk();
    $sums = collect(DB::getQueryLog())->filter(fn (array $q): bool => str_contains($q['query'], 'sum("lunar_order_lines"."quantity")'));
    DB::disableQueryLog();

    expect($sums)->toHaveCount(1);
});
