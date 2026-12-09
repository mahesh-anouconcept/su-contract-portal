<?php

use App\Lunar\Cart\CatalogueAvailability;
use App\Lunar\Cart\GuardedUnitPrice;
use Lunar\Pipelines\Cart\ApplyShipping;
use Lunar\Pipelines\Cart\Calculate;
use Lunar\Pipelines\Cart\CalculateLines;
use Lunar\Pipelines\Cart\CalculateShippingSubTotal;
use Lunar\Pipelines\Cart\CalculateTax;
use Lunar\Validation\Cart\ShippingOptionValidator;
use Lunar\Validation\Cart\ValidateCartForOrderCreation;
use Lunar\Validation\CartLine\CartLineQuantity;
use Lunar\Validation\CartLine\CartLineStock;

/*
 * Task 6B overrides of Lunar's cart config (each key replaces Lunar's whole key). Lines are priced
 * only by GuardedUnitPrice (the contract catalogue), discounts are not applied, availability is
 * the contract catalogue instead of customer-group pivots, and variant prices are not eager loaded.
 */
return [
    'pipelines' => [
        'cart' => [
            CalculateLines::class,
            ApplyShipping::class,
            CalculateShippingSubTotal::class,
            CalculateTax::class,
            Calculate::class,
        ],
        'cart_lines' => [
            GuardedUnitPrice::class,
        ],
    ],

    'validators' => [
        'add_to_cart' => [CartLineQuantity::class, CartLineStock::class, CatalogueAvailability::class],
        'update_cart_line' => [CartLineQuantity::class, CartLineStock::class, CatalogueAvailability::class],
        'remove_from_cart' => [],
        'set_shipping_option' => [ShippingOptionValidator::class],
        'order_create' => [ValidateCartForOrderCreation::class],
    ],

    'eager_load' => [
        'currency',
        'lines.purchasable.taxClass',
        'lines.purchasable.values',
        'lines.purchasable.product.thumbnail',
        'lines.purchasable.product',
        'lines.cart.currency',
    ],
];
