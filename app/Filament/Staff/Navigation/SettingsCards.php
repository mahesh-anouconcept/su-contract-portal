<?php

namespace App\Filament\Staff\Navigation;

use App\Filament\Staff\Pages\AllowanceRequestsPage;
use App\Filament\Staff\Pages\BusinessDetailsPage;
use App\Filament\Staff\Pages\ContractCatalogue;
use App\Filament\Staff\Pages\DispatchPage;
use App\Filament\Staff\Pages\IntegrationsPage;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Filament\Staff\Pages\ProductOptionsPage;
use App\Filament\Staff\Pages\RecycleBinPage;
use App\Filament\Staff\Resources\Roles\RoleResource;
use App\Filament\Staff\Resources\Staff\StaffResource;
use Filament\Pages\Page;
use Filament\Resources\Resource;

/**
 * The pages the Figma sidebar no longer lists. They live under Settings: the hub shows one card for each, and a
 * card shows only when that page's own canAccess() passes, so the hub reveals nothing a person could not open.
 */
final class SettingsCards
{
    /** @var array<class-string<Page|resource>, array{0: string, 1: string, 2: string}> page => title, what it is for, icon (a file in resources/svg/staff) */
    public const PAGES = [
        DispatchPage::class => ['Dispatch', 'Send approved orders to ShipStation and follow the batches.', 'orders'],
        PeopleDirectory::class => ['People directory', 'Find anyone in the contracts you may see, and act on their behalf.', 'contracts'],
        AllowanceRequestsPage::class => ['Allowance requests', 'Review requests to change a person’s allowance.', 'approvals'],
        ContractCatalogue::class => ['Contract catalogue', 'Choose the products and prices each contract can order.', 'products'],
        ProductOptionsPage::class => ['Sizes and options', 'The sizes and colours products can use, for every contract.', 'settings'],
        RecycleBinPage::class => ['Recycle bin', 'Restore archived records. Needs a one-time code.', 'history'],
        BusinessDetailsPage::class => ['Business details', 'Our legal name, ABN and bank details, printed on every tax invoice.', 'invoices'],
        IntegrationsPage::class => ['Integrations', 'Stripe and ShipStation keys, and when each last checked in.', 'settings'],
        StaffResource::class => ['Staff', 'Invite staff, switch them off and set which contracts they see.', 'contracts'],
        RoleResource::class => ['Roles', 'What each staff role may do.', 'approvals'],
    ];

    /**
     * The cards this person may open, in order.
     *
     * @return list<array{title: string, text: string, icon: string, url: string, page: class-string}>
     */
    public static function visible(): array
    {
        $cards = [];

        foreach (self::PAGES as $page => [$title, $text, $icon]) {
            if (! $page::canAccess()) {
                continue;
            }

            $cards[] = ['title' => $title, 'text' => $text, 'icon' => $icon, 'url' => is_subclass_of($page, Resource::class) ? $page::getUrl('index') : $page::getUrl(), 'page' => $page];
        }

        return $cards;
    }

    /** @return list<class-string> */
    public static function pages(): array
    {
        return array_keys(self::PAGES);
    }
}
