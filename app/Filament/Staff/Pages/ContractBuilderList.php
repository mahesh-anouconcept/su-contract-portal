<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use Filament\Pages\Page;
use Filament\Panel;

/**
 * The old Contract builder address (`/admin/contract-builder`). The area is now Contracts, so a saved link goes to the Contracts list.
 */
class ContractBuilderList extends Page
{
    protected static ?string $slug = 'contract-builder';

    protected static ?string $title = 'Contracts';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-builder-list';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    public function mount(): void
    {
        $this->redirect(ContractList::getUrl());
    }
}
