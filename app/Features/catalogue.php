<?php

use App\Filament\Staff\Pages\ProductOptionsPage;
use App\Filament\Staff\Resources\Products\ProductResource;

/** Products, variants, images and stock counts. */
return [
    'staff' => [
        'pages' => [
            ProductOptionsPage::class => ['routes' => ['pages.sizes-and-options', 'pages.old.sizes-and-options'], 'shield_exclude' => true],
        ],
        'resources' => [
            ProductResource::class => [
                'routes' => ['resources.catalogue-products.index', 'resources.catalogue-products.create', 'resources.catalogue-products.edit'],
                'shield_manage' => ['viewAny', 'create', 'update', 'delete'],
            ],
        ],
    ],
    'permissions' => [
        'Catalogue' => [
            'sort' => 70,
            'description' => 'Products, variants, images and stock counts that every contract can be given.',
            'labels' => [
                'ViewAny:Product' => 'See the product list',
                'Create:Product' => 'Add products',
                'Update:Product' => 'Edit products and their collections',
                'Delete:Product' => 'Archive products',
                'ViewAny:ProductVariant' => 'See variants (sizes, colours, SKUs)',
                'Create:ProductVariant' => 'Add variants',
                'Update:ProductVariant' => 'Edit variants',
                'Delete:ProductVariant' => 'Archive variants',
                'ViewAny:ProductImage' => 'See product images',
                'Create:ProductImage' => 'Upload product images',
                'Update:ProductImage' => 'Change the order of product images',
                'Delete:ProductImage' => 'Delete product images',
                'Manage:ProductOptionValues' => 'Add and rename option values such as sizes and colours',
                'Create:ProductOption' => 'Add a new option such as Size or Colour (also needs the option values permission)',
                'Update:ProductStock' => 'Set stock counts (a reason is required)',
            ],
        ],
    ],
    // The variant, image and stock permissions are tabs and buttons on the product screen.
    'action_only' => ['ViewAny:ProductVariant', 'Create:ProductVariant', 'Update:ProductVariant', 'Delete:ProductVariant', 'ViewAny:ProductImage', 'Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage', 'Update:ProductStock', 'Manage:ProductOptionValues', 'Create:ProductOption'],
];
