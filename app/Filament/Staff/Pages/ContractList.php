<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContractGrants;
use App\Auth\StaffContracts;
use App\Auth\StaffRoles;
use App\ContractEngine\AccountTree;
use App\ContractEngine\Components\RequiredFieldGroups;
use App\ContractEngine\ContractDates;
use App\ContractEngine\ContractParts;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Support\ContractContext;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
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
            Action::make('settings')
                ->label('Contract settings')
                ->icon('heroicon-m-cog-6-tooth')
                ->color('gray')
                ->visible(fn (): bool => ContractSettingsHub::canAccess())
                ->url(fn (): string => ContractSettingsHub::getUrl()),
            Action::make('create')
                ->label('New contract')
                ->icon('heroicon-m-plus')
                ->visible(fn (): bool => self::permits(self::CREATE_PERMISSION))
                ->modalHeading('New contract')
                ->modalDescription('Choose how to start.')
                ->modalSubmitActionLabel('Create custom contract')
                ->modalWidth('2xl')
                ->schema([
                    View::make('filament.staff.contract-builder.new-contract-choice'),
                    TextInput::make('name')->label('Contract name')->required()->maxLength(120)->helperText('How your team refers to it, for example “Harbour Hotels 2027”. It starts as a draft: nobody can order until it is set up and live.'),
                ])
                ->action(function (array $data) {
                    abort_unless(self::permits(self::CREATE_PERMISSION), 403);

                    $by = Auth::guard(StaffRoles::GUARD)->user();
                    // One transaction: a limited staff member must be able to open the contract they just made,
                    // so the contract never exists without the grant or its head office.
                    $contract = DB::transaction(function () use ($data, $by): Contract {
                        $contract = new Contract(['name' => trim(preg_replace('/\p{Cc}/u', '', (string) $data['name']) ?? ''), 'status' => ContractStatus::Draft]);
                        $contract->save();
                        // Every contract has a head office from the start: the first person invited belongs to it.
                        app(AccountTree::class)->createHeadOffice($contract);

                        if ($by instanceof Staff) {
                            app(StaffContractGrants::class)->grantToCreator($contract, $by);
                        }

                        return $contract;
                    });

                    // Every contract starts with the required field groups (Client details, Contract period, Main admin, Who pays and the rest).
                    if ($by instanceof Staff && $by->can(ContractParts::UPDATE_PERMISSION)) {
                        app(ContractContext::class)->run($contract, fn () => app(RequiredFieldGroups::class)->ensure($by));
                    }

                    return $this->redirect(ContractBlueprint::urlFor((string) $contract->slug));
                }),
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
            ->recordUrl(fn (Contract $record): string => ContractBlueprint::urlFor((string) $record->slug))
            ->emptyStateHeading('No contracts yet')
            ->emptyStateDescription('Start the first one with New contract.')
            ->emptyStateIcon('heroicon-o-rectangle-stack');
    }
}
