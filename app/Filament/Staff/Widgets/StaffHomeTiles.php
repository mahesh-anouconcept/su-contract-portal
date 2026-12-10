<?php

namespace App\Filament\Staff\Widgets;

use App\Allowances\StaffActor;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Reports\StaffReportReader;
use Filament\Facades\Filament;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Override;

/**
 * The staff home tiles (Task 11B). Counts come from StaffReportReader, so a limited person's counts
 * cover only the contracts they may see. A tile shows only to someone who holds the permission for the
 * page it links to (the orders desk, or the contract list), so a tile never reveals a count the person
 * could not open. Each count is one query; nothing is cached.
 */
class StaffHomeTiles extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        return self::mayOpenOrders() || self::mayOpenContracts();
    }

    /** @return list<Stat> */
    #[Override]
    protected function getStats(): array
    {
        $reader = app(StaffReportReader::class);
        $stats = [];

        if (self::mayOpenOrders()) {
            $today = now('Australia/Sydney')->startOfDay();
            $desk = OrdersDesk::getUrl();
            $stats[] = Stat::make('Waiting for our approval', $reader->awaitingApproval(null))
                ->url($desk.'?'.http_build_query(['tableFilters' => ['state' => ['value' => 'awaiting_approval']]]));
            $stats[] = Stat::make('Waiting for payment over 24 hours', $reader->awaitingPaymentOverDay(null))
                ->url($desk.'?'.http_build_query(['tableFilters' => ['state' => ['value' => 'awaiting_payment']]]));
            $stats[] = Stat::make('In transit (sent or part shipped)', $reader->inTransit(null))->url($desk);
            $stats[] = Stat::make('Failed refunds not repaid', $reader->failedRefundsNotRepaid(null))->url($desk);
            $stats[] = Stat::make('Orders today', $reader->ordersPlacedSince(null, $today))->url($desk);
            $stats[] = Stat::make('Orders this week', $reader->ordersPlacedSince(null, $today->copy()->startOfWeek()))->url($desk);
        }

        if (self::mayOpenContracts()) {
            $stats[] = Stat::make('Contracts ending within 60 days', $reader->contractsEndingWithin(null, 60))->url(ContractList::getUrl());
        }

        return $stats;
    }

    private static function mayOpenOrders(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), OrdersDesk::PERMISSION);
    }

    private static function mayOpenContracts(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), ContractList::VIEW_PERMISSION);
    }
}
