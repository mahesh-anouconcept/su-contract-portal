<?php

use App\Filament\Client\Pages\BulkOrder;
use App\Filament\Client\Pages\CartPage;
use App\Filament\Client\Pages\CheckoutPage;
use App\Filament\Client\Pages\OrderConfirmationPage;
use App\Filament\Client\Pages\ProductPage;
use App\Filament\Client\Pages\Shop;

/** The client shop: browse, cart, checkout and the order confirmation. */
return [
    'client' => [
        'pages' => [
            Shop::class => ['routes' => ['pages.shop']],
            ProductPage::class => ['routes' => ['pages.product-page']],
            CartPage::class => ['routes' => ['pages.cart']],
            CheckoutPage::class => ['routes' => ['pages.checkout']],
            OrderConfirmationPage::class => ['routes' => ['pages.order-confirmation-page']],
            BulkOrder::class => ['routes' => ['pages.bulk-order']],
        ],
    ],
];
