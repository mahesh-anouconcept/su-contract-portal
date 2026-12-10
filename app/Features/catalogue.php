<?php

use App\Filament\Staff\Resources\Products\ProductResource;

/** Products, variants, images and stock counts. */
return [
    'staff' => [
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
                'Update:ProductStock' => 'Set stock counts (a reason is required)',
            ],
        ],
    ],
    // The variant, image and stock permissions are tabs and buttons on the product screen.
    'action_only' => ['ViewAny:ProductVariant', 'Create:ProductVariant', 'Update:ProductVariant', 'Delete:ProductVariant', 'ViewAny:ProductImage', 'Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage', 'Update:ProductStock'],
];
