<?php

namespace App\Filament\Staff\Pages;

use Filament\Schemas\Components\View;
use Livewire\Attributes\Url;

/**
 * Saved-view tabs for a staff inbox: each tab is one named query (a StaffInboxReader tab), kept in the
 * address as `?tab=` so a dashboard tile, a bookmark or a shared link opens the same list. An unknown
 * value is ignored and the first tab is used. Changing tab goes back to page one.
 *
 * The page names its tabs (key => label) and how to count one; a tab may be a link to another page
 * instead (key => url), shown after the others.
 */
trait HasInboxTabs
{
    #[Url(as: 'tab')]
    public string $activeTab = '';

    /** @return array<string, string> tab key => label */
    abstract protected function inboxTabs(): array;

    /** How many rows a tab holds, for its badge (null: no badge). */
    abstract protected function inboxTabCount(string $tab): ?int;

    /** @return array<string, array{label: string, url: string}> tabs that open another page */
    protected function inboxLinkTabs(): array
    {
        return [];
    }

    public function setInboxTab(string $tab): void
    {
        if (array_key_exists($tab, $this->inboxTabs())) {
            $this->activeTab = $tab;
            $this->resetPage();
        }
    }

    /** The tab in use: the one in the address when it is known, otherwise the first. */
    protected function currentTab(): string
    {
        return array_key_exists($this->activeTab, $this->inboxTabs()) ? $this->activeTab : (string) array_key_first($this->inboxTabs());
    }

    protected function inboxTabsView(): View
    {
        return View::make('filament.staff.inbox-tabs')->viewData(fn (): array => [
            'tabs' => collect($this->inboxTabs())->map(fn (string $label, string $key): array => ['key' => $key, 'label' => $label, 'count' => $this->inboxTabCount($key)])->values()->all(),
            'links' => $this->inboxLinkTabs(),
            'active' => $this->currentTab(),
        ]);
    }

    /** The contract chosen in the table's contract filter, for the badges (a number, or null). */
    protected function chosenContract(): ?int
    {
        $value = $this->tableFilters['contract']['value'] ?? null;

        return is_numeric($value) ? (int) $value : null;
    }
}
