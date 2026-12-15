<?php

namespace App\Filament\Staff\Navigation;

use App\Auth\PanelAccess;
use App\Filament\Staff\Pages\AllowanceRequestsPage;
use App\Filament\Staff\Pages\BusinessDetailsPage;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\DispatchPage;
use App\Filament\Staff\Pages\IntegrationsPage;
use App\Filament\Staff\Pages\InvoicesPage;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Filament\Staff\Pages\RecycleBinPage;
use App\Filament\Staff\Pages\ReturnsDesk;
use App\Filament\Staff\Pages\StaffActivityLog;
use App\Filament\Staff\Pages\StaffReports;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Filament\Staff\Resources\Roles\RoleResource;
use App\Filament\Staff\Resources\Staff\StaffResource;
use App\Lunar\StaffDashboard;
use App\Reports\DashboardPeriod;
use App\Reports\StaffDashboardFigures;
use App\Support\StaffIcon;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;

/**
 * The staff sidebar: Home, Contracts and Products, the Work queues, Reports, then Admin. Contract pages are reached only inside a contract. An item
 * is listed only when the person may open its page (canAccess), and a heading with no items is left out.
 * The count badges come from the same readers as the dashboard tiles, so they count only what the person may see.
 * Pages the design drops from the sidebar sit under Settings (SettingsCards).
 */
final class StaffNavigation
{
    public static function build(NavigationBuilder $builder): NavigationBuilder
    {
        $groups = [
            '' => [
                self::item('Home', StaffDashboard::class, 'home', ['pages.dashboard']),
                self::item('Contracts', ContractList::class, 'contracts', ['pages.contracts', 'pages.contract-*', 'pages.accounts', 'pages.delivery-addresses', 'pages.people-addresses', 'pages.allowances.setup', 'pages.allowances.people', 'pages.staff-contract-access', 'pages.old.*']),
                self::item('Products', ProductResource::class, 'products', ['resources.catalogue-products.*', 'pages.sizes-and-options']),
            ],
            'Work' => [
                self::item('Orders', OrdersDesk::class, 'orders', ['pages.order-desk', 'pages.order-desk-record', 'pages.order-batch-record', 'pages.order-packing-slip*', 'pages.old.order-desk-*']),
                self::item('Approvals', OrderApprovalsPage::class, 'approvals', ['pages.order-approvals'], badge: fn (): int => self::counts()['us']),
                self::item('Allowance requests', AllowanceRequestsPage::class, 'approvals', ['pages.allowances.requests']),
                self::item('Returns', ReturnsDesk::class, 'returns', ['pages.returns-desk', 'pages.return-record', 'pages.old.returns-desk-*'], badge: fn (): int => self::counts()['returns_to_inspect']),
                self::item('Invoices', InvoicesPage::class, 'invoices', ['pages.invoices', 'pages.invoice-record', 'pages.old.invoices-*']),
                self::item('Dispatch', DispatchPage::class, 'orders', ['pages.dispatch']),
                self::item('People', PeopleDirectory::class, 'contracts', ['pages.people-directory', 'pages.person-record', 'pages.acting-session-record', 'pages.old.people-directory-*']),
            ],
            ' ' => [
                self::item('Reports', StaffReports::class, 'reports', ['pages.reports', 'pages.contract-overview']),
            ],
            'Admin' => [
                self::item('Business details', BusinessDetailsPage::class, 'invoices', ['pages.business-details']),
                self::item('Integrations', IntegrationsPage::class, 'settings', ['pages.integrations']),
                self::item('Staff', StaffResource::class, 'contracts', ['resources.staff.*']),
                self::item('Roles', RoleResource::class, 'approvals', ['resources.roles.*']),
                self::item('Activity log', StaffActivityLog::class, 'history', ['pages.activity']),
                self::item('Recycle bin', RecycleBinPage::class, 'history', ['pages.recycle-bin']),
            ],
        ];

        return $builder->groups(collect($groups)
            ->map(fn (array $items, string $label): NavigationGroup => NavigationGroup::make(trim($label) === '' ? null : $label)->items(array_values(array_filter($items))))
            ->filter(fn (NavigationGroup $group): bool => $group->getItems() !== [])
            ->values()->all());
    }

    /**
     * @param  class-string  $page
     * @param  list<string>  $routes  route names after "filament.lunar.", "*" allowed, that keep the item lit
     * @param  (callable(): int)|null  $badge
     */
    private static function item(string $label, string $page, string $icon, array $routes, ?callable $badge = null): ?NavigationItem
    {
        if (! $page::canAccess()) {
            return null;
        }

        $item = NavigationItem::make($label)
            ->url(is_subclass_of($page, Resource::class) ? $page::getUrl('index', panel: PanelAccess::STAFF_PANEL) : $page::getUrl(panel: PanelAccess::STAFF_PANEL))
            ->icon(StaffIcon::svg($icon))
            ->isActiveWhen(fn (): bool => request()->routeIs(array_map(fn (string $route): string => 'filament.lunar.'.$route, $routes)));

        if ($badge !== null) {
            $item->badge(fn (): ?string => ($count = $badge()) > 0 ? number_format($count) : null);
        }

        return $item;
    }

    /** @return array{us: int, returns_to_inspect: int} */
    private static function counts(): array
    {
        return app(StaffDashboardFigures::class)->attention(DashboardPeriod::from('30d'));
    }
}
