<?php

namespace App\Auth;

/**
 * Every staff permission that may be stored, in Shield's naming scheme (`ViewAny:Staff`), with the
 * plain-language label and area people see on the roles screen. Raw names are never shown.
 *
 * A test keeps this list equal to the permissions Shield generates for the open resources, so a
 * resource opened in a later task must add its labels here first.
 */
final class StaffPermissions
{
    /**
     * Areas in display order. Orders, Customers and Settings join as their screens open.
     *
     * @var array<string, array{description: string, permissions: array<string, string>}>
     */
    public const AREAS = [
        'Staff' => [
            'description' => 'Southern Uniforms staff accounts, their roles and their sign-in access.',
            'permissions' => [
                'ViewAny:Staff' => 'See the staff list',
                'Create:Staff' => 'Invite staff and resend invitations',
                'Update:Staff' => 'Change staff roles, deactivate and reactivate staff',
            ],
        ],
        'Client people' => [
            'description' => 'People in client contracts: who can sign in to each contract’s portal.',
            'permissions' => [
                'Create:Membership' => 'Invite a contract’s main client admin',
            ],
        ],
        'Catalogue' => [
            'description' => 'Products, variants, images and stock counts that every contract can be given.',
            'permissions' => [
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
        'Contract catalogue' => [
            'description' => 'Which products each contract sells, and at what price. Prices are what the client pays.',
            'permissions' => [
                'ViewAny:ContractCatalogue' => 'Open a contract’s catalogue',
                'Update:ContractProduct' => 'Choose the products and variants a contract sells',
                'Update:ContractPrice' => 'Change a contract’s prices (a reason is required)',
            ],
        ],
        'Roles' => [
            'description' => 'The roles staff can hold, and what each role allows.',
            'permissions' => [
                'ViewAny:Role' => 'See roles',
                'Create:Role' => 'Create roles',
                'Update:Role' => 'Edit roles',
                'Delete:Role' => 'Delete roles',
            ],
        ],
    ];

    /**
     * Permissions used by actions that are not a Shield resource of their own, so Shield doesn't
     * generate them: the variant, image and stock screens (tabs and buttons on the product screen),
     * the contract catalogue page, and Create:Membership (moves to the people directory, task 11A).
     */
    public const ACTION_ONLY = [
        'Create:Membership',
        'ViewAny:ProductVariant', 'Create:ProductVariant', 'Update:ProductVariant', 'Delete:ProductVariant',
        'ViewAny:ProductImage', 'Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage',
        'Update:ProductStock',
        'ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice',
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(array_merge(...array_column(self::AREAS, 'permissions')));
    }

    public static function label(string $name): string
    {
        foreach (self::AREAS as $area) {
            if (isset($area['permissions'][$name])) {
                return $area['permissions'][$name];
            }
        }

        return $name;
    }
}
