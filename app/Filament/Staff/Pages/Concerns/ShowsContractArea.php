<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Enums\ContractGroup;
use App\Filament\Staff\Pages\ContractEditor;
use App\Filament\Staff\Support\BackToEditor;
use App\Filament\Staff\Support\ContractArea;
use App\Models\Contract;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Facades\View;

/**
 * Gives a contract page the shared contract-area header (breadcrumb, client, status, tabs) above its own title and actions.
 * The page names its tab with `areaSection()` and gives the contract with `areaContract()` (null: no header, e.g. no contract chosen).
 */
trait ShowsContractArea
{
    abstract protected function areaSection(): string;

    abstract protected function areaContract(): ?Contract;

    /** Opened at an old address (the page's route named `pages.old.*`): redirect into the contract area. */
    public function mountShowsContractArea(): void
    {
        if (request()->routeIs('*pages.contract-branding')) {
            abort_unless(static::canAccess(), 403);
            ContractArea::redirectToEditorBranding((string) request()->route('contract'));
        }

        if (request()->routeIs('*pages.old.*')) {
            abort_unless(static::canAccess(), 403);
            ContractArea::redirectOldAddress(static::class);
        }
    }

    public function getHeader(): ?ViewContract
    {
        $contract = $this->areaContract();

        return View::make('filament.staff.contract-area.page-header', [
            'area' => $contract === null ? null : ContractArea::headerData($contract, $this->areaSection(), null, static::class),
            'back' => $contract === null || ! ContractEditor::canAccess() ? null : $this->backLink($contract),
            'title' => $this->getTitle(),
            'subheading' => $this->getSubheading(),
            'actions' => $this->getCachedHeaderActions(),
        ]);
    }

    /**
     * The editor group this page edits in the older way, for the "Back to {client} contract" link (none for pages that have no group).
     *
     * @return array{label: string, url: string}|null
     */
    private function backLink(Contract $contract): ?array
    {
        $group = match ($this->areaSection()) {
            'people' => ContractGroup::Accounts,
            'products' => ContractGroup::Catalogue,
            'allowances' => ContractGroup::Ordering,
            default => null,
        };

        return $group === null ? null : ['label' => '← Back to '.($contract->client_name ?? $contract->name).' contract', 'url' => BackToEditor::url($contract->slug, $group)];
    }

    /** After a page's own contract switcher changes the contract, put the contract's address in the browser bar (no reload). */
    protected function showContractInAddress(?Contract $contract): void
    {
        if ($contract !== null) {
            $this->js('window.history.replaceState({}, "", '.json_encode(static::getUrl(['contract' => $contract->slug]), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES).')');
        }
    }
}
