<?php

namespace App\Filament\Staff\Pages;

use App\Auth\StaffContracts;
use App\Filament\Staff\Support\ContractArea;
use Illuminate\Contracts\View\View as ViewContract;

/**
 * For a global staff desk (orders, approvals, returns, invoices, allowance requests, people) that can be opened inside one contract.
 * `?contract=<slug>` filters the table to that contract (only a contract the person may see is used, anything else is ignored),
 * and a table already filtered to one contract shows that contract's shared header, tabs and sub-tabs.
 */
trait FiltersByContract
{
    /** Applies `?contract=<slug>` to the table's contract filter, before the first render. */
    public function mountFiltersByContract(): void
    {
        $asked = request()->query('contract');
        $contract = is_string($asked) && $asked !== '' ? StaffContracts::findBySlug($asked) : null;

        // Links from the dashboard tiles carry the filter in Filament's own form (`tableFilters[contract][value]=<id>`).
        $id = (is_array(request()->query('tableFilters')) ? request()->query('tableFilters') : [])['contract']['value'] ?? null;
        $contract ??= is_numeric($id) ? StaffContracts::find((int) $id) : null;

        if ($contract !== null) {
            $this->tableFilters['contract']['value'] = $contract->id;
        }
    }

    /**
     * When the table's contract filter names a contract the person may see, the page shows that contract's shared header
     * and tabs (this page is one of its Orders, Invoices, Allowances or People pages); otherwise the normal page header.
     */
    public function getHeader(): ?ViewContract
    {
        $id = $this->chosenContract();
        $contract = $id === null ? null : StaffContracts::find($id);

        if ($contract === null) {
            return parent::getHeader();
        }

        $section = match (true) {
            $this instanceof InvoicesPage => 'invoices',
            $this instanceof AllowanceRequestsPage => 'allowances',
            $this instanceof PeopleDirectory => 'people',
            default => 'orders',
        };

        return view('filament.staff.contract-area.page-header', [
            'area' => ContractArea::headerData($contract, $section, null, static::class),
            'back' => null,
            'title' => $this->getTitle(),
            'subheading' => $this->getSubheading(),
            'actions' => $this->getCachedHeaderActions(),
        ]);
    }

    /** The contract chosen in the table's contract filter, for the badges (a number, or null). */
    protected function chosenContract(): ?int
    {
        $value = $this->tableFilters['contract']['value'] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }
}
