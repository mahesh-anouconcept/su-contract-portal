<?php

namespace App\Filament\Staff\Pages;

/**
 * For the orders desk and people pages: the page's own canAccess() is asked again on every Livewire
 * request, not only when the page opens, so a permission taken away mid-session ends the page.
 */
trait ChecksDeskAccess
{
    /** Runs on boot, which comes before hydrate(): a refused person is stopped before any record is looked up. */
    public function bootChecksDeskAccess(): void
    {
        abort_unless(static::canAccess(), 403);
    }
}
