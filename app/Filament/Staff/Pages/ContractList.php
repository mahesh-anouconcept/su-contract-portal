<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\RestoreGrants;
use App\Auth\StaffContracts;
use App\Auth\StaffRoles;
use App\ContractEngine\ContractDates;
use App\ContractEngine\ContractLifecycle;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractStatus;
use App\Filament\Outcome;
use App\Models\Contract;
use App\Restore\RecycleBin;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Lunar\Admin\Models\Staff;

/**
 * The Contracts area's front page: every contract the person may see (name, template, status and last day of ordering), with search and a
 * status filter. A row opens the contract page. "Contract settings" is for whoever holds the library permission; "New contract" needs
 * "Create a contract" and is the only place a contract is added.
 */
class ContractList extends Page implements HasTable
{
    use InteractsWithTable;

    public const VIEW_PERMISSION = 'ViewAny:Contract';

    public const CREATE_PERMISSION = 'Create:Contract';

    protected static ?string $slug = 'contracts';

    protected static ?string $title = 'Contracts';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return self::permits(self::VIEW_PERMISSION);
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    public function getSubheading(): ?string
    {
        return 'Every contract you can see. Open one to set it up, or start a new one.';
    }

    /**
     * The top bar's breadcrumb: the last item is this page, unlinked.
     *
     * @return list<array{label: string, url: string|null}>
     */
    public static function crumbs(?string $ignored = null): array
    {
        return [['label' => 'Contracts', 'url' => null]];
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('create')
                ->label('New contract')
                ->icon('heroicon-m-plus')
                ->visible(fn (): bool => self::permits(self::CREATE_PERMISSION))
                ->url(fn (): string => NewContractAssistant::getUrl()),
        ];
    }

    /** @var array<int, string|null>|null */
    private ?array $endDates = null;

    /** The end date in the live version (one query for the whole page, G2). */
    private function endDateOf(Contract $contract): ?string
    {
        $this->endDates ??= ContractDates::endDatesFor($this->getTableRecords()->items());

        return $this->endDates[$contract->id] ?? null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => StaffContracts::query())
            ->defaultSort('name')
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->searchPlaceholder('Search contracts')
            ->columns([
                TextColumn::make('name')->label('Contract')->searchable()->sortable()->weight('medium')->limit(48)->tooltip(fn (Contract $record): string => (string) $record->name),
                // Contract templates arrive with Guided start (BP2d); until then every contract is built by hand.
                TextColumn::make('template')->label('Template')->state('Custom')->color('gray'),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (ContractStatus $state): string => $state->label())
                    ->color(fn (ContractStatus $state): string => $state->color()),
                TextColumn::make('live_ends_on')->label('Last day of ordering')->state(fn (Contract $record): ?string => $this->endDateOf($record))->date('d/m/Y')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options([
                    ContractStatus::Draft->value => 'Draft',
                    ContractStatus::Live->value => 'Live',
                    ContractStatus::Ending->value => 'Ending',
                    ContractStatus::Suspended->value => 'Suspended',
                    ContractStatus::Ended->value => 'Ended',
                ]),
            ])
            ->recordActions([$this->editAction(), $this->deactivateAction(), $this->activateAction(), $this->deleteAction()])
            ->recordUrl(fn (Contract $record): string => ContractBlueprint::urlFor((string) $record->slug))
            ->emptyStateHeading('No contracts yet')
            ->emptyStateDescription('Start the first one with New contract.')
            ->emptyStateIcon('heroicon-o-rectangle-stack');
    }

    /** @var array<string, bool> */
    private array $may = [];

    /** One permission check for the whole page, not one for each row. */
    private function may(string $permission): bool
    {
        return $this->may[$permission] ??= self::permits($permission);
    }

    private function mayDelete(): bool
    {
        return $this->may['delete'] ??= RestoreGrants::allows(Auth::guard(StaffRoles::GUARD)->user());
    }

    private function staff(): Staff
    {
        $staff = Auth::guard(StaffRoles::GUARD)->user();
        abort_unless($staff instanceof Staff, 403);

        return $staff;
    }

    /** Edit: rename the contract (a row click opens it). Needs the permission to change contracts. */
    private function editAction(): Action
    {
        return Action::make('edit')->iconButton()->icon('heroicon-o-pencil-square')->tooltip('Edit')->label('Edit')
            ->visible(fn (): bool => $this->may(ContractParts::UPDATE_PERMISSION))
            ->modalHeading('Edit contract')->modalSubmitActionLabel('Save')
            ->fillForm(fn (Contract $record): array => ['name' => $record->name])
            ->schema([TextInput::make('name')->label('Name')->required()->maxLength(120)])
            ->action(fn (Contract $record, array $data) => Outcome::run(function () use ($record, $data): void {
                $name = trim((string) $data['name']);

                // Names are unique whatever the capitals; the contracts shown here are the ones this person may see.
                if (StaffContracts::query()->whereKeyNot($record->getKey())->pluck('name')->contains(fn (string $other): bool => mb_strtolower($other) === mb_strtolower($name))) {
                    throw new ContractRulesRefused('A contract with this name already exists. Use a different name, for example with the year.');
                }

                app(ContractContext::class)->run($record, fn () => app(ContractParts::class)->renameContract((int) $record->getKey(), $name, $this->staff()));
            }, 'Contract renamed'));
    }

    /** Deactivate: nobody can place a new order (the contract is Suspended); its history stays. */
    private function deactivateAction(): Action
    {
        return Action::make('deactivate')->iconButton()->icon('heroicon-o-pause-circle')->tooltip('Deactivate')->label('Deactivate')->color('warning')
            ->visible(fn (Contract $record): bool => $this->may(ContractLifecycle::SUSPEND_PERMISSION) && in_array($record->status, [ContractStatus::Live, ContractStatus::Ending], true))
            ->requiresConfirmation()->modalHeading('Deactivate this contract?')
            ->modalDescription('People can still sign in and look, but nobody can place a new order. History stays. You can activate it again.')
            ->action(fn (Contract $record) => Outcome::run(
                fn () => app(ContractContext::class)->run($record, fn () => app(ContractLifecycle::class)->suspend($this->staff())),
                'Contract deactivated',
            ));
    }

    /** Activate: ordering opens again (the contract goes back to Live, or to Ending or Ended if its dates say so). */
    private function activateAction(): Action
    {
        return Action::make('activate')->iconButton()->icon('heroicon-o-play-circle')->tooltip('Activate')->label('Activate')->color('success')
            ->visible(fn (Contract $record): bool => $this->may(ContractLifecycle::SUSPEND_PERMISSION) && $record->status === ContractStatus::Suspended)
            ->requiresConfirmation()->modalHeading('Activate this contract?')
            ->action(fn (Contract $record) => Outcome::run(
                fn () => app(ContractContext::class)->run($record, fn () => app(ContractLifecycle::class)->resume($this->staff())),
                'Contract activated',
            ));
    }

    /** Delete archives the contract: nothing is removed. It asks a fresh one-time code, and can be restored from the recycle bin. */
    private function deleteAction(): Action
    {
        return Action::make('delete')->iconButton()->icon('heroicon-o-trash')->tooltip('Delete')->label('Delete')->color('danger')
            ->visible(fn (Contract $record): bool => $this->mayDelete() && $record->status !== ContractStatus::Archived)
            ->modalHeading('Delete this contract?')
            ->modalDescription('The contract is archived, not removed: its data is hidden and its people can no longer sign in. You can restore it from the recycle bin.')
            ->schema([Outcome::codeField(fn (): bool => true)])
            ->action(function (Contract $record, array $data): void {
                if (! Outcome::confirmCode(RecycleBin::DELETE_CONTRACT, RecycleBin::target($record), $data['code'] ?? null)) {
                    return;
                }

                Outcome::run(fn () => app(RecycleBin::class)->archiveContract($record, $this->staff()), 'Contract archived');
            });
    }
}
