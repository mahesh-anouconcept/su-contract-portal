<?php

namespace App\Filament\Concerns;

use App\Filament\Outcome;
use App\Models\Audit;
use App\Models\Contract;
use App\Restore\Recoverable;
use App\Restore\RecycleBin;
use Filament\Actions\Action;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Lunar\Admin\Models\Staff;

/**
 * The recycle bin list shared by the staff and the client screens: deleted records of one kind in
 * one contract, each with a Restore action that asks for a fresh code. The screens only pass the
 * record to RecycleBin, which decides who may act and runs every check again.
 */
trait ListsRecycleBin
{
    /** @return list<class-string<Model&Recoverable>> */
    abstract protected function binTypes(): array;

    /** Sets the contract this list reads. False when none is chosen, so nothing is listed. */
    abstract protected function bindContract(): bool;

    abstract protected function mayRestore(): bool;

    abstract protected function restoreRecord(Model $record): void;

    abstract protected function codeGuard(): string;

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    /** @return class-string<Model&Recoverable> */
    protected function selectedType(): string
    {
        $chosen = $this->tableFilters['kind']['value'] ?? null;

        return in_array($chosen, $this->binTypes(), true) ? $chosen : $this->binTypes()[0];
    }

    /** @param  list<mixed>  $extraFilters */
    protected function binTable(Table $table, array $extraFilters = []): Table
    {
        $kinds = collect($this->binTypes())->mapWithKeys(fn (string $class): array => [$class => $class::recycleTypeLabel()])->all();

        return $table
            ->query(function (): Builder {
                if (! $this->bindContract()) {
                    return Contract::query()->whereKey(0);
                }

                return $this->selectedType()::onlyTrashed();
            })
            ->columns([
                TextColumn::make('label')->label('Record')->state(fn (Model $record): string => $record instanceof Recoverable ? $record->recycleLabel() : ''),
                TextColumn::make('kind')->label('Kind')->state(fn (Model $record): string => $record instanceof Recoverable ? $record::recycleTypeLabel() : ''),
                TextColumn::make('deleted_at')->label('Deleted')->dateTime('d M Y, g:i a', 'Australia/Sydney')->sortable(),
                TextColumn::make('deleted_by')->label('Deleted by')->state(fn (Model $record): string => self::deletedBy($record)),
            ])
            ->defaultSort('deleted_at', 'desc')
            ->filters([
                ...$extraFilters,
                SelectFilter::make('kind')->label('Kind')->options($kinds)->default($this->binTypes()[0])
                    ->selectablePlaceholder(false)->query(fn (Builder $query): Builder => $query),
            ], FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->emptyStateHeading('Nothing deleted here')
            ->emptyStateDescription('Deleted records of this kind will appear here until someone restores them.')
            ->recordActions([$this->restoreAction(), ...$this->extraBinActions()]);
    }

    /** @return list<Action> */
    protected function extraBinActions(): array
    {
        return [];
    }

    protected function restoreAction(): Action
    {
        return Action::make('restore')
            ->label('Restore')
            ->icon('heroicon-m-arrow-uturn-left')
            ->visible(fn (): bool => $this->mayRestore())
            ->modalHeading(fn (Model $record): string => 'Restore '.($record instanceof Recoverable ? $record->recycleLabel() : 'this record').'?')
            ->modalDescription('The record comes back as it was deleted. People come back deactivated. This changes the contract, so we ask for a fresh code.')
            ->modalSubmitActionLabel('Restore')
            ->schema([Outcome::codeField(fn (): bool => true)])
            ->action(function (Model $record, array $data): void {
                if (Outcome::confirmCode(RecycleBin::RESTORE, RecycleBin::target($record), $data['code'] ?? null, $this->codeGuard())) {
                    Outcome::run(fn () => $this->restoreRecord($record), 'Restored');
                }
            });
    }

    private static function deletedBy(Model $record): string
    {
        /** @var Audit|null $audit */
        $audit = $record->audits()->where('event', 'deleted')->latest('id')->first(); // @phpstan-ignore method.notFound
        $person = $audit?->user;

        return match (true) {
            $person instanceof Staff => $person->full_name.' (staff)',
            $person instanceof Model => (string) $person->getAttribute('name'),
            default => 'Unknown',
        };
    }
}
