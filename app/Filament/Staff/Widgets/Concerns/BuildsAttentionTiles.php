<?php

namespace App\Filament\Staff\Widgets\Concerns;

use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\IntegrationsPage;
use App\Filament\Staff\Pages\InvoicesPage;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\ReturnsDesk;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Filament\Staff\Widgets\DashboardAccess;
use App\Reports\DashboardPeriod;
use App\Reports\StaffDashboardFigures;
use Illuminate\Support\Str;

/**
 * The six "Needs attention" rows (Figma 13:336), plus three alerts shown only when non-zero, and the total the greeting quotes. A row shows only to someone who
 * may open the page it links to, so neither the row nor the total counts something the person could not open.
 * Each row opens the page and saved-view tab whose query it counted, with the contract choice carried over.
 */
trait BuildsAttentionTiles
{
    /**
     * @return list<array{key: string, icon: string, tone: string, label: string, note: string, count: int, url: string}>
     */
    protected function attentionTiles(DashboardPeriod $period): array
    {
        $counts = app(StaffDashboardFigures::class)->attention($period);
        $filters = ['tableFilters' => ['contract' => ['value' => $period->contractId ?? '']], 'tableSearch' => ''];
        $link = fn (string $page, string $tab): string => $page::getUrl().'?'.http_build_query(['tab' => $tab, ...$filters]);
        $tiles = [];

        if (DashboardAccess::approvals()) {
            $tiles[] = ['key' => 'us', 'icon' => 'heroicon-o-check-circle', 'tone' => 'warning', 'label' => 'Approvals waiting',
                'note' => $counts['us'] === 0 ? 'Nothing is waiting' : 'Oldest '.$counts['us_oldest_days'].' '.Str::plural('day', $counts['us_oldest_days']).' · '.$counts['us_contracts'].' '.Str::plural('contract', $counts['us_contracts']),
                'count' => $counts['us'], 'url' => $link(OrderApprovalsPage::class, 'us')];
        }

        if (DashboardAccess::orders()) {
            $tiles[] = ['key' => 'to_ship', 'icon' => 'heroicon-o-paper-airplane', 'tone' => 'teal', 'label' => 'Ready to send to ShipStation', 'note' => 'Approved and paid', 'count' => $counts['to_ship'], 'url' => $link(OrdersDesk::class, 'to_ship')];
            $tiles[] = ['key' => 'payment_failed', 'icon' => 'heroicon-o-credit-card', 'tone' => 'danger', 'label' => 'Failed card payments', 'note' => $this->dollarsAndCents($counts['payment_failed_cents']).' at risk', 'count' => $counts['payment_failed'], 'url' => $link(OrdersDesk::class, 'payment_failed')];
            // Not in Figma 13:2, so shown only when something is wrong: a failed refund is money owed to a client.
            if ($counts['refunds_failed'] > 0) {
                $tiles[] = ['key' => 'refunds_failed', 'icon' => 'heroicon-o-receipt-refund', 'tone' => 'danger', 'label' => 'Failed refunds not repaid', 'note' => 'Stripe could not refund; repay another way', 'count' => $counts['refunds_failed'], 'url' => $link(OrdersDesk::class, 'refund_failed')];
            }
        }

        if (DashboardAccess::returns()) {
            $tiles[] = ['key' => 'returns_to_inspect', 'icon' => 'heroicon-o-inbox-arrow-down', 'tone' => 'violet', 'label' => 'Returns to inspect', 'note' => $counts['returns_late'].' past the '.StaffDashboardFigures::RETURN_TARGET_DAYS.'-day target', 'count' => $counts['returns_to_inspect'], 'url' => $link(ReturnsDesk::class, 'to_inspect')];
        }

        if (ProductResource::canAccess()) {
            $tiles[] = ['key' => 'low_stock', 'icon' => 'heroicon-o-cube', 'tone' => 'warning', 'label' => 'Low stock sizes', 'note' => $counts['low_stock']['note'], 'count' => $counts['low_stock']['count'], 'url' => ProductResource::getUrl('index')];
        }

        if (DashboardAccess::contracts()) {
            $tiles[] = ['key' => 'no_admin', 'icon' => 'heroicon-o-users', 'tone' => 'info', 'label' => 'Contracts without a main admin', 'note' => $counts['no_admin']['note'], 'count' => $counts['no_admin']['count'], 'url' => ContractList::getUrl()];
        }

        // Also off Figma, so shown only when there is something to act on.
        if (DashboardAccess::invoices() && $counts['invoices_overdue'] > 0) {
            $tiles[] = ['key' => 'invoices_overdue', 'icon' => 'heroicon-o-document-text', 'tone' => 'warning', 'label' => 'Invoices overdue', 'note' => 'Past the due date, still owed', 'count' => $counts['invoices_overdue'], 'url' => $link(InvoicesPage::class, 'overdue')];
        }

        if (DashboardAccess::integrations() && $counts['shipstation_errors'] > 0) {
            $tiles[] = ['key' => 'shipstation_errors', 'icon' => 'heroicon-o-exclamation-triangle', 'tone' => 'danger', 'label' => 'ShipStation errors', 'note' => 'The last check failed', 'count' => $counts['shipstation_errors'], 'url' => IntegrationsPage::getUrl()];
        }

        return $tiles;
    }

    private function dollarsAndCents(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }
}
