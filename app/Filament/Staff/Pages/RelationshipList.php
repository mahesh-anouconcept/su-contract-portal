<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\ContractEngine\Components\CanvasEdits;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\Components\ContractBoards;
use App\ContractEngine\Components\Relationships;
use App\ContractEngine\ContractParts;
use App\Filament\Staff\Pages\Concerns\EditsContractBoard;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View as ViewContract;

/**
 * Relationships (`/admin/contract-settings/relationships`): every connection between fields in the contracts the person may see, as a
 * plain sentence ("Staff details › Site takes its choices from Sites › Site name"), with a contract filter. "New relationship" and
 * "Change" open a dialog (This field, How, That field). The save goes through the same path as the Contract page (CanvasEdits, then
 * ContractParts::saveMany), so it needs "Change how a contract is set up" and every rule and refusal there applies. The page is for
 * whoever holds "Manage block library". The browser sends a contract address and card and field ids only; each is checked on the server.
 */
class RelationshipList extends Page
{
    use EditsContractBoard;

    protected static ?string $slug = 'contract-settings/relationships';

    protected static ?string $title = 'Relationships';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'relationships';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ComponentLibrary::PERMISSION);
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    /**
     * The top bar's breadcrumb: the last item is this page, unlinked.
     *
     * @return list<array{label: string, url: string|null}>
     */
    public static function crumbs(?string $ignored = null): array
    {
        return [['label' => 'Contracts', 'url' => ContractList::getUrl()], ['label' => 'Contract settings', 'url' => ContractSettingsHub::getUrl()], ['label' => 'Relationships', 'url' => null]];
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
            View::make('filament.staff.contract-builder.relationships')->viewData(fn (): array => [
                'backUrl' => ContractSettingsHub::getUrl(),
                'contracts' => app(Relationships::class)->all(),
                'builtIn' => Relationships::builtIn(),
                'canEdit' => self::permits(ContractParts::UPDATE_PERMISSION),
                'hows' => [Relationships::FROM => Relationships::HOWS[Relationships::FROM], Relationships::VARY => Relationships::HOWS[Relationships::VARY]],
            ]),
        ]);
    }

    /**
     * Makes or changes one relationship: the field (a card and field id of the contract) takes its choices from, or is different for each
     * choice of, another field.
     *
     * @return array{ok: bool, message: string}
     */
    public function saveRelationship(string $contract, string $card, string $field, string $how, string $targetCard, string $targetField): array
    {
        abort_unless(self::canAccess(), 403);
        $this->requireUpdate();
        $found = StaffContracts::findBySlug($contract);
        abort_if($found === null, 404);

        $this->contractId = $found->id;
        $this->enterContract();
        $this->loaded = $this->tokens();

        if (! in_array($how, [Relationships::FROM, Relationships::VARY], true)) {
            return $this->answer(false, 'Pick how the fields are linked.');
        }

        $label = null;

        foreach (app(ContractBoards::class)->board(false)['cards'] as $each) {
            foreach ($each['fields'] as $one) {
                if ($each['id'] === $card && $one['id'] === $field) {
                    $label = $one['label'];
                }
            }
        }

        if ($label === null) {
            return $this->answer(false, 'That field isn’t in this contract.');
        }

        return $this->change(
            fn (CanvasEdits $edits): string => $edits->saveField($card, $field, ['label' => $label, 'mode' => $how === Relationships::FROM ? 'from' : 'vary', 'source' => ['card' => $targetCard, 'field' => $targetField]]),
            fn (): string => 'Saved',
        );
    }

    /**
     * @return array{ok: bool, message: string}
     */
    protected function answer(bool $ok, string $message): array
    {
        $this->skipRender();

        return ['ok' => $ok, 'message' => $message];
    }
}
