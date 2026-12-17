<?php

use App\Allowances\Allowances;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\Checkout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Channel;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\TaxClass;
use Lunar\Models\TaxRate;
use Lunar\Models\TaxRateAmount;
use Lunar\Models\TaxZone;

/*
 * Storefront and checkout (Task 13A).
 */

/**
 * A shop in a new contract (the current contract afterwards): clientWorld() with a live version,
 * a "Tops" product in a two-unit allowance group with two sizes at $1000.00 ex GST, a "Cap" with no
 * allowance at $500.00 ex GST, and an address on the East branch. Prices carry 10 percent GST.
 * Returns clientWorld() plus: tops (variant S), topsM, cap (variants), topsProduct, capProduct,
 * group, version. The East people have started their allowance.
 *
 * @param  array<string, mixed>  $whoPays
 * @param  array<string, mixed>  $approvals
 * @param  list<string>  $destinations
 * @param  list<array<string, mixed>>  $fields
 * @param  bool  $publish  false leaves the contract with no live version
 * @param  string  $whoOrders  the who_can_order block: people, others or both
 * @return array<string, mixed>
 */
function shopWorld(array $whoPays = ['payer_model' => 'allowance', 'card_extras_allowed' => true], array $approvals = ['mode' => 'none'], int $allowance = 2, array $destinations = ['branch'], array $fields = [], bool $publish = true, string $whoOrders = 'both', bool $legacy = false): array
{
    if (! Language::query()->where('default', true)->exists()) {
        Language::factory()->create(['code' => 'en', 'default' => true]);
    }

    if (! Channel::query()->where('default', true)->exists()) {
        Channel::factory()->create(['default' => true]);
    }

    $aud = Currency::query()->where('code', 'AUD')->first() ?? Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2, 'default' => true]);
    $taxClass = TaxClass::query()->where('default', true)->first() ?? TaxClass::factory()->create(['default' => true]);

    if (! TaxZone::query()->where('default', true)->exists()) {
        $zone = TaxZone::factory()->create(['zone_type' => 'country', 'default' => true, 'price_display' => 'tax_exclusive']);
        TaxRateAmount::factory()->create(['tax_rate_id' => TaxRate::factory()->create(['tax_zone_id' => $zone->id, 'name' => 'GST'])->id, 'tax_class_id' => $taxClass->id, 'percentage' => 10]);
    }

    $w = clientWorld(published: $publish);
    $parts = orderRuleParts($whoPays, $approvals, $whoOrders);
    $parts['delivery'] = contractParts($destinations)['delivery'];

    if ($fields !== []) {
        $parts['ordering'][] = ['type' => 'custom_fields', 'data' => ['fields' => $fields]];
    }

    $w['version'] = $publish ? publishContractVersion($parts, legacy: $legacy) : null;
    $w['contract']->refresh(); // publishing saved the contract again
    $group = CustomerGroup::query()->sole();
    $product = function (string $name, array $skus) use ($taxClass, $group, $aud): array {
        $product = Product::factory()->create(['status' => 'published', 'attribute_data' => collect(['name' => new TranslatedText(collect(['en' => new Text($name)]))])]);
        $variants = [];

        foreach ($skus as $sku => $cents) {
            $variant = ProductVariant::factory()->for($product, 'product')->create(['sku' => $sku, 'tax_class_id' => $taxClass->id, 'stock' => 100, 'purchasable' => 'in_stock']);
            catalogueSelection($variant);
            cataloguePrice($variant->id, $group->id, $aud->id, $cents);
            $variants[] = $variant;
        }

        return [$product, $variants];
    };

    [$tops, [$w['tops'], $w['topsM']]] = $product('Polo shirt', [fake()->unique()->bothify('POLO-S-####') => 1000, fake()->unique()->bothify('POLO-M-####') => 1000]);
    [$cap, [$w['cap']]] = $product('Cap', [fake()->unique()->bothify('CAP-####') => 500]);
    $w['topsProduct'] = $tops->id;
    $w['capProduct'] = $cap->id;
    $w['group'] = allowanceGroup('Tops', [$tops->id], [['kind' => 'replacement', 'quantity' => $allowance]]);
    giveAddress($w['east']);

    foreach (['eastUser', 'westUser', 'eastAdmin', 'owner'] as $who) {
        app(Allowances::class)->start($w[$who]);
    }

    return $w;
}

/** The signed-in person's cart gets $quantity of a variant, through the real cart service. */
function stockCart(Membership $member, ProductVariant $variant, int $quantity): void
{
    actAs($member);
    app(ContractCart::class)->add($variant->id, $quantity);
}

/** Everything checkout writes, plus the audit count, to prove a refused checkout changed nothing. */
function checkoutData(): string
{
    return json_encode([
        DB::table('lunar_orders')->orderBy('id')->get(),
        DB::table('lunar_order_lines')->orderBy('id')->get(),
        DB::table('lunar_order_addresses')->orderBy('id')->get(),
        DB::table('order_details')->orderBy('id')->get(),
        DB::table('order_state_changes')->orderBy('id')->get(),
        DB::table('allowance_entries')->orderBy('id')->get(),
        DB::table('lunar_carts')->orderBy('id')->get(),
        DB::table('lunar_cart_lines')->orderBy('id')->get(),
        DB::table('audits')->count(),
    ]);
}

/*
 * Client order screens (Task 13B).
 */

/** Places an order through the real checkout: $buyer fills their cart and orders for $wearer, sent to the wearer's branch. */
function placeShopOrder(Membership $buyer, Membership $wearer, ProductVariant $variant, int $quantity = 1): OrderDetail
{
    stockCart($buyer, $variant, $quantity);
    actAs($buyer);

    return app(Checkout::class)->place($wearer->id, 'branch:'.$wearer->account_id, [], (string) Str::uuid());
}
