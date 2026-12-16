<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Enums\ContractStatus;
use App\Models\Contract;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/**
 * The Contract builder area: the contracts a person may build, each with a "Build" link to its canvas.
 * It is separate from Contracts, which is for running a contract. The list is limited to the contracts
 * the person may see (StaffContracts::query()), and the canvas checks again.
 */
class ContractBuilderList extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'contract-builder';

    protected static ?string $title = 'Contract builder';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-builder-list';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    public function getSubheading(): ?string
    {
        return 'Build how each client’s contract works: its components, fields and answers.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newContract')
                ->label('+ New contract')
                ->color('gray')
                ->disabled()
                ->tooltip('Coming later'),
        ];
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
            ])
            ->recordUrl(fn (Contract $record): string => ContractBlueprint::urlFor($record->slug))
            ->recordActions([
                Action::make('build')->label('Build')->icon('heroicon-m-arrow-right')->color('gray')
                    ->url(fn (Contract $record): string => ContractBlueprint::urlFor($record->slug)),
            ])
            ->emptyStateHeading('No contracts yet')
            ->emptyStateDescription('Contracts appear here once they exist.')
            ->emptyStateIcon('heroicon-o-wrench-screwdriver');
    }
}
