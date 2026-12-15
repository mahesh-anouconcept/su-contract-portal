<?php

namespace App\Filament\Staff\Pages;

use App\Auth\StaffContracts;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\TimeWindows;
use App\Enums\AllowanceMode;
use App\Filament\Staff\Pages\Concerns\ShowsContractArea;
use App\Models\Contract;
use App\Models\ContractVersion;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * A contract's published versions: which one is live, which are scheduled, and what each says
 * about delivery, checkout fields and time windows. New versions are published from the contract
 * builder ("Check and publish"), which needs "Publish a new contract version".
 */
class ContractVersionHistory extends Page implements HasTable
{
    use InteractsWithTable;
    use ShowsContractArea;
    use WorksInOneContract;

    protected static ?string $slug = 'contract-versions';

    protected static ?string $title = 'Contract versions';

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    /** Reached from the contract hub. */
    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-duplicate';

    protected static ?int $navigationSort = 7;

    public static function canAccess(): bool
    {
        return self::permits(ContractVersions::VIEW_PERMISSION);
    }

    public function getSubheading(): ?string
    {
        return $this->contractId === null ? null : $this->contractName().': every order keeps the version it was placed under.';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->contractId === null ? Text::make('No contracts yet. Create a contract first.') : EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->chooseContractAction(),
            Action::make('openBuilder')
                ->label('Open in the contract builder')
                ->icon('heroicon-m-wrench-screwdriver')
                ->color('gray')
                ->visible(fn (): bool => $this->contractId !== null && ContractBuilder::canAccess())
                ->url(fn (): string => ContractBuilder::getUrl(['contract' => $this->contractSlug()])),
        ];
    }

    public function table(Table $table): Table
    {
        $live = fn (): ?int => once(fn (): ?int => app(ContractVersions::class)->live()?->id);

        return $table
            ->query(fn () => ContractVersion::query()->with('publisher'))
            ->defaultSort('number', 'desc')
            ->columns([
                TextColumn::make('number')->label('Version')->formatStateUsing(fn (int $state): string => "v{$state}"),
                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (ContractVersion $record): string => match (true) {
                        $record->id === $live() => 'Live',
                        ! $record->hasStarted() => 'Scheduled',
                        default => 'Earlier',
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Live' => 'success',
                        'Scheduled' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('effective_from')->label('Starts')->date('j M Y', TimeWindows::ZONE),
                TextColumn::make('allowance_mode')->label('Allowance changes')->formatStateUsing(fn (AllowanceMode $state): string => $state->label()),
                TextColumn::make('published_at')->label('Published')->dateTime('j M Y, g:i a', TimeWindows::ZONE)
                    ->description(fn (ContractVersion $record): string => 'by '.($record->publisher->full_name ?? 'unknown')),
            ])
            ->emptyStateHeading('No versions yet')
            ->emptyStateDescription('Publish the first version so people can place orders.')
            ->recordActions([
                Action::make('view')
                    ->label('View')
                    ->icon('heroicon-m-eye')
                    ->color('gray')
                    ->modalHeading(fn (ContractVersion $record): string => "Version {$record->number}")
                    ->modalContent(fn (ContractVersion $record) => view('filament.staff.contract-version', [
                        'destinations' => ContractSnapshot::deliveryDestinations($record->snapshot),
                        'fields' => ContractSnapshot::customFields($record->snapshot),
                        'windows' => $record->snapshot['windows'],
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
            ]);
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/history';
    }

    protected function areaSection(): string
    {
        return 'history';
    }

    protected function areaContract(): ?Contract
    {
        return $this->contractId === null ? null : StaffContracts::query()->find($this->contractId);
    }
}
