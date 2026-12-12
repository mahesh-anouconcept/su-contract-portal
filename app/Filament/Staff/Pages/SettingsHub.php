<?php

namespace App\Filament\Staff\Pages;

use App\Filament\Staff\Navigation\SettingsCards;
use Filament\Pages\Page;
use Override;

/**
 * Settings (Figma sidebar "Admin"): one card for each page the sidebar no longer lists. A card appears only when
 * the person may open that page, and the hub itself opens only when at least one card would show. The cards
 * hold links only; every page behind a card still checks its own access.
 */
class SettingsHub extends Page
{
    protected static ?string $slug = 'settings';

    protected static ?string $title = 'Settings';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.staff.pages.settings-hub';

    public static function canAccess(): bool
    {
        return SettingsCards::visible() !== [];
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        return ['cards' => SettingsCards::visible()];
    }
}
