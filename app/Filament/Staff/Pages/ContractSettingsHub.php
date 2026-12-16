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
 * Contract settings (`/admin/contract-settings`): the landing page for the three things that every contract shares. It is for whoever
 * holds "Manage block library" (the super admin), and it changes nothing itself.
 */
class ContractSettingsHub extends Page
{
    protected static ?string $slug = 'contract-settings';

    protected static ?string $title = 'Contract settings';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-settings';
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
        return [['label' => 'Contracts', 'url' => ContractList::getUrl()], ['label' => 'Contract settings', 'url' => null]];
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
        return $schema->components([
            View::make('filament.staff.contract-builder.settings')->viewData(fn (): array => [
                'backUrl' => ContractList::getUrl(),
                'rows' => [
                    ['name' => 'Templates', 'about' => 'The starting set of field groups and default values for each kind of contract.', 'icon' => 'heroicon-o-rectangle-group', 'url' => TemplatesPage::getUrl(), 'soon' => true],
                    ['name' => 'Field groups', 'about' => 'Reusable groups of fields, such as Staff details or Delivery. See where each is used.', 'icon' => 'heroicon-o-squares-2x2', 'url' => FieldGroupList::getUrl(), 'soon' => false],
                    ['name' => 'Relationships', 'about' => 'How fields link, for example a Site takes its choices from Sites.', 'icon' => 'heroicon-o-arrows-right-left', 'url' => RelationshipList::getUrl(), 'soon' => false],
                ],
            ]),
        ]);
    }
}
