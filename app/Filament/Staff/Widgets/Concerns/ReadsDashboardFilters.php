<?php

namespace App\Filament\Staff\Widgets\Concerns;

use App\Reports\DashboardPeriod;
use Livewire\Attributes\Url;

/**
 * The dashboard's date range and contract choice, read from the address (`?range=&from=&to=&contract=`). The
 * dashboard filter bar is a plain form that reloads the page, so every widget starts from the same values.
 * Nothing is trusted: DashboardPeriod turns the raw text into a known preset or a valid range, and drops a
 * contract the signed-in person may not see, before any query runs.
 */
trait ReadsDashboardFilters
{
    #[Url(as: 'range')]
    public ?string $range = null;

    #[Url(as: 'from')]
    public ?string $from = null;

    #[Url(as: 'to')]
    public ?string $to = null;

    #[Url(as: 'contract')]
    public ?string $contract = null;

    protected function period(): DashboardPeriod
    {
        return DashboardPeriod::from($this->range, $this->from, $this->to, $this->contract);
    }
}
