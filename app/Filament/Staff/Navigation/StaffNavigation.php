<?php

namespace App\Filament\Staff\Navigation;

use App\Auth\PanelAccess;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\FieldGroupList;
use App\Filament\Staff\Pages\InvoicesPage;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\RecycleBinPage;
use App\Filament\Staff\Pages\RelationshipList;
use App\Filament\Staff\Pages\ReturnsDesk;
use App\Filament\Staff\Pages\SettingsHub;
use App\Filament\Staff\Pages\StaffActivityLog;
use App\Filament\Staff\Pages\StaffReports;
use App\Filament\Staff\Pages\TemplatesPage;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Lunar\StaffDashboard;
use App\Reports\DashboardPeriod;
use App\Reports\StaffDashboardFigures;
use App\Support\StaffIcon;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;

/**
 * The staff sidebar: Home, then Work, Contracts, Manage and Admin. Contracts is a heading only (owner, 17/12/2026); its four pages sit under it. An item
 * is listed only when the person may open its page (canAccess), and a heading with no items is left out.
 * The count badges come from the same readers as the dashboard tiles, so they count only what the person may see.
 * Pages the design drops from the sidebar sit under Settings (SettingsCards).
 */
final class StaffNavigation
{
    public static function build(NavigationBuilder $builder): NavigationBuilder
    {
        $home = self::item('Home', StaffDashboard::class, 'home', ['pages.dashboard']);
        $groups = [
            'Work' => [
                self::item('Orders', OrdersDesk::class, 'orders', ['pages.order-desk', 'pages.order-desk.*']),
                self::item('Approvals', OrderApprovalsPage::class, 'approvals', ['pages.order-approvals'], badge: fn (): int => self::counts()['us']),
                self::item('Returns', ReturnsDesk::class, 'returns', ['pages.returns-desk', 'pages.returns-desk.*'], badge: fn (): int => self::counts()['returns_to_inspect']),
                self::item('Invoices', InvoicesPage::class, 'invoices', ['pages.invoices', 'pages.invoices.*']),
            ],
            'Contracts' => [
                self::item('All contracts', ContractList::class, 'contracts', ['pages.contracts', 'pages.contract-builder-list', 'pages.contract-blueprint']),
                self::item('Templates', TemplatesPage::class, 'templates', ['pages.contract-templates']),
                self::item('Field groups', FieldGroupList::class, 'field-groups', ['pages.field-groups', 'pages.contract-component']),
                self::item('Relationships', RelationshipList::class, 'relationships', ['pages.relationships']),
            ],
            'Manage' => [
                self::item('Products', ProductResource::class, 'products', ['resources.catalogue-products.*']),
                self::item('Reports', StaffReports::class, 'reports', ['pages.reports']),
            ],
            'Admin' => [
                self::activityAndTrash(),
                self::item('Settings', SettingsHub::class, 'settings', ['pages.settings', ...self::settingsRoutes()]),
            ],
        ];

        return $builder
            ->items(array_filter([$home]))
            ->groups(collect($groups)
                ->map(fn (array $items, string $label): NavigationGroup => NavigationGroup::make($label)->items(array_values(array_filter($items))))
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

    /** "Activity & trash" opens the activity log; the recycle bin is the other half for a person who may only restore. */
    private static function activityAndTrash(): ?NavigationItem
    {
        $page = match (true) {
            StaffActivityLog::canAccess() => StaffActivityLog::class,
            RecycleBinPage::canAccess() => RecycleBinPage::class,
            default => null,
        };

        return $page === null ? null : self::item('Activity & trash', $page, 'history', ['pages.activity', 'pages.recycle-bin']);
    }

    /**
     * The routes of the pages that now sit under Settings, so Settings stays lit on each of them.
     *
     * @return list<string>
     */
    private static function settingsRoutes(): array
    {
        return ['pages.dispatch', 'pages.people-directory', 'pages.people-directory.*', 'pages.allowances.requests', 'pages.sizes-and-options', 'pages.business-details', 'pages.integrations', 'pages.contract-catalogue', 'resources.staff.*', 'resources.roles.*'];
    }

    /** @return array{us: int, returns_to_inspect: int} */
    private static function counts(): array
    {
        return app(StaffDashboardFigures::class)->attention(DashboardPeriod::from('30d'));
    }
}
