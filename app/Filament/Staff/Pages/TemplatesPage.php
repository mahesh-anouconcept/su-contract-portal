<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\ContractEngine\Starts\ContractTemplates;
use App\ContractEngine\Starts\StarterTemplates;
use App\Exceptions\Refusal;
use App\Models\ContractTemplate;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use Lunar\Admin\Models\Staff;

/**
 * Templates (`/admin/contracts/templates`): the saved starting points. Each is a copy of one contract's setup and holds no client data
 * (a template is saved from a contract's page, "Save as template"). Whoever holds the template permission may rename, delete and restore
 * them. Every write goes through ContractTemplates, which re-reads the permission. Starting a contract from one is on New contract.
 */
class TemplatesPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'contracts/templates';

    protected static ?string $title = 'Templates';

    protected static bool $shouldRegisterNavigation = false;

    /** Show the deleted templates (each can be restored) instead of the kept ones. */
    #[Url]
    public bool $deleted = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-templates';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractTemplates::MANAGE);
    }

    /**
     * The top bar's breadcrumb: the last item is this page, unlinked.
     *
     * @return list<array{label: string, url: string|null}>
     */
    public static function crumbs(?string $ignored = null): array
    {
        return [['label' => 'Contracts', 'url' => ContractList::getUrl()], ['label' => 'Templates', 'url' => null]];
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getHeader(): ?ViewContract
    {
        return view('filament.staff.contract-builder.page-header', ['backUrl' => null, 'backLabel' => null]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('addStarters')
                ->label('Add starter templates')
                ->icon('heroicon-m-plus')
                ->visible(fn (): bool => ! $this->deleted)
                ->requiresConfirmation()
                ->modalHeading('Add the starter templates?')
                ->modalDescription('Adds Employer pays, Employee pays by card, Allowance (items) and Allowance (money). Any that already exist are skipped.')
                ->action(fn () => $this->change(fn (Staff $by) => app(StarterTemplates::class)->seed($by), 'Starter templates added')),
            Action::make('toggleDeleted')
                ->label(fn (): string => $this->deleted ? 'Show templates' : 'Show deleted')
                ->icon(fn (): string => $this->deleted ? 'heroicon-m-rectangle-group' : 'heroicon-m-trash')
                ->color('gray')
                ->action(function (): void {
                    $this->deleted = ! $this->deleted;
                    $this->resetTable();
                }),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(function (): Collection {
                abort_unless(self::canAccess(), 403);
                $query = $this->deleted ? ContractTemplate::onlyTrashed() : ContractTemplate::query();

                return $query->with('creator')->orderBy('name')->get(['id', 'name', 'source_contract_name', 'created_by', 'created_at', 'deleted_at'])
                    ->map(fn (ContractTemplate $template): array => [
                        'id' => $template->id,
                        'name' => $template->name,
                        'by' => $template->creator->full_name,
                        'when' => $template->created_at->timezone('Australia/Sydney')->format('d/m/Y H:i'),
                        'from' => $template->source_contract_name,
                    ])->keyBy('id');
            })
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->label('Template')->weight('medium')->limit(50)->tooltip(fn (array $record): string => $record['name']),
                TextColumn::make('by')->label('Created by'),
                TextColumn::make('when')->label('Created'),
                TextColumn::make('from')->label('From contract')->limit(40)->tooltip(fn (array $record): string => $record['from']),
            ])
            ->recordActions([
                Action::make('rename')->label('Rename')->icon('heroicon-m-pencil-square')->iconButton()->tooltip('Rename template')
                    ->visible(fn (): bool => ! $this->deleted)
                    ->modalHeading('Rename template')->modalSubmitActionLabel('Save')
                    ->fillForm(fn (array $record): array => ['name' => $record['name']])
                    ->schema([TextInput::make('name')->label('Name')->required()->maxLength(100)])
                    ->action(fn (array $record, array $data) => $this->change(fn (Staff $by) => app(ContractTemplates::class)->rename((int) $record['id'], (string) $data['name'], $by), 'Template renamed')),
                Action::make('delete')->label('Delete')->icon('heroicon-m-trash')->iconButton()->color('danger')->tooltip('Delete template')
                    ->visible(fn (): bool => ! $this->deleted)
                    ->requiresConfirmation()->modalHeading('Delete this template?')->modalDescription('Contracts already made from it are not changed. You can restore it from the deleted list.')
                    ->action(fn (array $record) => $this->change(fn (Staff $by) => app(ContractTemplates::class)->delete((int) $record['id'], $by), 'Template deleted')),
                Action::make('restore')->label('Restore')->icon('heroicon-m-arrow-uturn-left')->iconButton()->tooltip('Restore template')
                    ->visible(fn (): bool => $this->deleted)
                    ->action(fn (array $record) => $this->change(fn (Staff $by) => app(ContractTemplates::class)->restore((int) $record['id'], $by), 'Template restored')),
            ])
            ->emptyStateHeading($this->deleted ? 'No deleted templates' : 'No templates yet')
            ->emptyStateDescription($this->deleted ? null : 'Choose Add starter templates, or open a contract and choose Save as template.')
            ->emptyStateIcon('heroicon-o-rectangle-group');
    }

    /** Runs one write as the signed-in person and tells them how it went. */
    private function change(\Closure $write, string $done): void
    {
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff && self::canAccess(), 403);

        try {
            $write($by);
        } catch (Refusal|AuthorizationException $refused) {
            Notification::make()->title($refused->getMessage())->danger()->persistent()->send();

            return;
        }

        $this->flushCachedTableRecords();
        Notification::make()->title($done)->success()->send();
    }
}
