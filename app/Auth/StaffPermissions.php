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
                'ViewAny:PersonAddress' => 'See people’s delivery addresses',
                'Update:PersonAddress' => 'Add and change people’s delivery addresses',
            ],
        ],
        'Orders' => [
            'description' => 'Orders that wait for Southern Uniforms approval, and cancelling orders.',
            'permissions' => [
                'Approve:Order' => 'Approve or reject orders that need Southern Uniforms approval',
                'Cancel:Order' => 'Cancel an order',
            ],
        ],
        'Contracts' => [
            'description' => 'Each contract’s setup in the contract builder, its published versions, where its orders can be delivered, and how its portal looks.',
            'permissions' => [
                'ViewAny:Contract' => 'See contracts and how they are set up',
                'Create:Contract' => 'Create a contract',
                'Update:Contract' => 'Change how a contract is set up',
                'ViewAny:ContractVersion' => 'See contract versions',
                'Publish:Contract' => 'Publish a new contract version',
                'ViewAny:Account' => 'See branch, site and sub-agent delivery addresses',
                'Update:Account' => 'Change delivery addresses and mark sub-agents',
                'ViewAny:ContractBranding' => 'See each contract’s brand',
                'Update:ContractBranding' => 'Change a contract’s logo, colours, name and help contact',
            ],
        ],
        'Allowances' => [
            'description' => 'Uniform allowances in client contracts: how many items people get, and changes to one person’s allowance.',
            'permissions' => [
                'Update:Contract' => 'Set up allowance groups, rules and resets',
                'Adjust:Allowance' => 'Adjust a person’s allowance, approve requests and cover paid items',
            ],
        ],
        'Emails' => [
            'description' => 'Which optional emails each contract sends. Required emails cannot be switched off.',
            'permissions' => [
                'View:ContractEmailsPage' => 'Switch optional emails on or off for a contract',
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
     * Permissions used by actions that have no staff screen of their own, so Shield doesn't generate them.
     * Create:Membership moves to the people directory screen (task 11A), Update:Contract to the contract
     * screen (task 8), and the Contracts permissions belong to staff pages (task 12C). Adjust:Allowance is an
     * action permission. The variant, image and stock permissions are tabs and buttons on the product
     * screen, and the contract catalogue ones belong to its page (task 18).
     */
    public const ACTION_ONLY = ['Create:Membership', 'ViewAny:Contract', 'Create:Contract', 'Update:Contract', 'Adjust:Allowance', 'ViewAny:ContractVersion', 'Publish:Contract', 'ViewAny:Account', 'Update:Account', 'ViewAny:ContractBranding', 'Update:ContractBranding', 'ViewAny:PersonAddress', 'Update:PersonAddress', 'Approve:Order', 'Cancel:Order', 'ViewAny:ProductVariant', 'Create:ProductVariant', 'Update:ProductVariant', 'Delete:ProductVariant', 'ViewAny:ProductImage', 'Create:ProductImage', 'Update:ProductImage', 'Delete:ProductImage', 'Update:ProductStock', 'ViewAny:ContractCatalogue', 'Update:ContractProduct', 'Update:ContractPrice'];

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
