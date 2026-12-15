<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\ContractEngine\ContractDates;
use App\Enums\ContractStatus;
use App\Models\Contract;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Every contract: name, client, status and end date, with search and a status filter. Staff with
 * "See contracts" open one in the builder; "Create a contract" adds a new draft.
 */
class ContractList extends Page implements HasTable
{
    use InteractsWithTable;

    public const VIEW_PERMISSION = 'ViewAny:Contract';

    public const CREATE_PERMISSION = 'Create:Contract';

    protected static ?string $slug = 'contracts';

    protected static ?string $title = 'Contracts';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static ?int $navigationSort = 1;

    public static function canAccess(): bool
    {
        return self::permits(self::VIEW_PERMISSION);
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    /**
     * The top bar's trail: just "Contracts".
     *
     * @return array{label: string, url: string|null, current: string}
     */
    public static function trail(?string $ignored = null): array
    {
        return ['label' => 'Contracts', 'url' => null, 'current' => 'Contracts'];
    }

    public function getSubheading(): ?string
    {
        return 'Set up each client’s contract here: what they can order, who pays, where it goes.';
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
                ->url(fn (): string => NewContract::getUrl()),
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
            ->columns([
                TextColumn::make('name')->label('Contract')->searchable()->sortable()->weight('medium'),
                TextColumn::make('client_name')->label('Client')->searchable()->placeholder('Not set yet'),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (ContractStatus $state): string => $state->label())
                    ->color(fn (ContractStatus $state): string => $state->color()),
                TextColumn::make('live_ends_on')->label('Ends')->state(fn (Contract $record): ?string => $this->endDateOf($record))->date('j M Y')->placeholder('Continues'),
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
            ->recordUrl(fn (Contract $record): string => ContractHub::getUrl(['contract' => $record->slug]))
            ->recordActions([
                Action::make('open')->label('Open')->icon('heroicon-m-arrow-right')->color('gray')
                    ->url(fn (Contract $record): string => ContractHub::getUrl(['contract' => $record->slug])),
            ])
            ->emptyStateHeading('No contracts yet')
            ->emptyStateDescription('Create the first one.')
            ->emptyStateIcon('heroicon-o-rectangle-stack');
    }
}
