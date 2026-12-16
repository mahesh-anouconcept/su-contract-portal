<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\ContractEngine\Components\ComponentLibrary;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View as ViewContract;

/**
 * Templates (`/admin/contract-settings/templates`): a placeholder until Guided start (BP2d). It holds no data and changes nothing.
 */
class TemplatesPage extends Page
{
    protected static ?string $slug = 'contract-settings/templates';

    protected static ?string $title = 'Templates';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-templates';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ComponentLibrary::PERMISSION);
    }

    /**
     * The top bar's breadcrumb: the last item is this page, unlinked.
     *
     * @return list<array{label: string, url: string|null}>
     */
    public static function crumbs(?string $ignored = null): array
    {
        return [['label' => 'Contracts', 'url' => ContractList::getUrl()], ['label' => 'Contract settings', 'url' => ContractSettingsHub::getUrl()], ['label' => 'Templates', 'url' => null]];
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return '';
    }

    public function getHeader(): ?ViewContract
    {
        return null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([View::make('filament.staff.contract-builder.templates')->viewData(fn (): array => ['backUrl' => ContractSettingsHub::getUrl()])]);
    }
}
