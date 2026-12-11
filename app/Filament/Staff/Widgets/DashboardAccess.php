<?php

namespace App\Filament\Staff\Widgets;

use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\IntegrationsPage;
use App\Filament\Staff\Pages\InvoicesPage;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\ReturnsDesk;
use App\Filament\Staff\Pages\StaffActivityLog;

/**
 * Which dashboard parts a person sees: a part shows only to someone who may open the page it links to, so
 * a tile never reveals a count the person could not open.
 */
final class DashboardAccess
{
    public static function orders(): bool
    {
        return OrdersDesk::canAccess();
    }

    public static function approvals(): bool
    {
        return OrderApprovalsPage::canAccess();
    }

    public static function returns(): bool
    {
        return ReturnsDesk::canAccess();
    }

    public static function invoices(): bool
    {
        return InvoicesPage::canAccess();
    }

    public static function integrations(): bool
    {
        return IntegrationsPage::canAccess();
    }

    public static function contracts(): bool
    {
        return ContractList::canAccess();
    }

    public static function activity(): bool
    {
        return StaffActivityLog::canAccess();
    }

    public static function any(): bool
    {
        return self::orders() || self::approvals() || self::returns() || self::invoices() || self::contracts();
    }
}
