<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Pages\IntegrationsPage;
use App\Filament\Staff\Pages\InvoicesPage;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\ReturnsDesk;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use App\Reports\StaffDashboardFigures;
use Filament\Widgets\Widget;
use Override;

/**
 * The work waiting today, one row each with a coloured icon tile (Figma "Needs attention"). Each tile opens the page and saved-view tab whose query it counted (StaffDashboardFigures
 * and the list ask StaffInboxReader for the same tab), with the contract choice carried over, so the number and the
 * list agree. A tile shows only to someone who may open its page.
 */
class NeedsAttention extends Widget
{
    use ReadsDashboardFilters;

    protected static bool $isLazy = false;

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 1;

    protected string $view = 'filament.staff.dashboard.needs-attention';

    public static function canView(): bool
    {
        return DashboardAccess::any();
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        $period = $this->period();
        $counts = app(StaffDashboardFigures::class)->attention($period);
        $filters = ['tableFilters' => ['contract' => ['value' => $period->contractId ?? '']], 'tableSearch' => ''];
        $link = fn (string $page, string $tab): string => $page::getUrl().'?'.http_build_query(['tab' => $tab, ...$filters]);
        $tiles = [];

        if (DashboardAccess::approvals()) {
            $tiles[] = ['key' => 'us', 'icon' => 'heroicon-o-check-circle', 'tone' => 'warning', 'label' => 'Waiting for our approval', 'note' => 'Southern Uniforms steps', 'count' => $counts['us'], 'url' => $link(OrderApprovalsPage::class, 'us')];
            $tiles[] = ['key' => 'client', 'icon' => 'heroicon-o-users', 'tone' => 'info', 'label' => 'Stuck with client approvers', 'note' => 'Their own approval steps', 'count' => $counts['client'], 'url' => $link(OrderApprovalsPage::class, 'client')];
        }

        if (DashboardAccess::orders()) {
            $tiles[] = ['key' => 'to_ship', 'icon' => 'heroicon-o-paper-airplane', 'tone' => 'teal', 'label' => 'To ship', 'note' => 'Approved, not yet shipped', 'count' => $counts['to_ship'], 'url' => $link(OrdersDesk::class, 'to_ship')];
            $tiles[] = ['key' => 'refunds_failed', 'icon' => 'heroicon-o-receipt-refund', 'tone' => 'danger', 'label' => 'Failed refunds not repaid', 'note' => 'Stripe could not refund; repay another way', 'count' => $counts['refunds_failed'], 'url' => $link(OrdersDesk::class, 'refund_failed')];
            $tiles[] = ['key' => 'payment_failed', 'icon' => 'heroicon-o-credit-card', 'tone' => 'danger', 'label' => 'Payment failed', 'note' => 'Payment never arrived', 'count' => $counts['payment_failed'], 'url' => $link(OrdersDesk::class, 'payment_failed')];
        }

        if (DashboardAccess::returns()) {
            $tiles[] = ['key' => 'returns_to_inspect', 'icon' => 'heroicon-o-inbox-arrow-down', 'tone' => 'violet', 'label' => 'Returns to inspect', 'note' => 'Approved, items not yet received', 'count' => $counts['returns_to_inspect'], 'url' => $link(ReturnsDesk::class, 'to_inspect')];
        }

        if (DashboardAccess::invoices()) {
            $tiles[] = ['key' => 'invoices_overdue', 'icon' => 'heroicon-o-document-text', 'tone' => 'warning', 'label' => 'Invoices overdue', 'note' => 'Past the due date, still owed', 'count' => $counts['invoices_overdue'], 'url' => $link(InvoicesPage::class, 'overdue')];
        }

        if (DashboardAccess::integrations()) {
            $tiles[] = ['key' => 'shipstation_errors', 'icon' => 'heroicon-o-exclamation-triangle', 'tone' => 'danger', 'label' => 'ShipStation errors', 'note' => 'The last check failed', 'count' => $counts['shipstation_errors'], 'url' => IntegrationsPage::getUrl()];
        }

        return ['tiles' => $tiles];
    }
}
