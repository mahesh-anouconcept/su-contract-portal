<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\RestoreGrants;
use App\Auth\StaffContracts;
use App\Auth\StaffRoles;
use App\Enums\ContractStatus;
use App\Filament\Concerns\ListsRecycleBin;
use App\Filament\Outcome;
use App\Models\Contract;
use App\Models\Membership;
use App\Restore\RecycleBin;
use App\Restore\RestoreRefused;
use App\Support\ContractContext;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Lunar\Admin\Models\Staff;
use UnitEnum;

/**
 * The staff recycle bin: deleted records of any contract, with restore, rebuild from audit, and
 * contract archive and archive restore. Only people passing `restore.any` see it; every action
 * asks for its own fresh code and RecycleBin checks everything again.
 */
class RecycleBinPage extends Page implements HasTable
{
    use InteractsWithTable;
    use ListsRecycleBin;

    protected static ?string $slug = 'recycle-bin';

    protected static ?string $title = 'Recycle bin';

    protected static ?string $navigationLabel = 'Recycle bin';

    protected static string|UnitEnum|null $navigationGroup = 'Admin';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-trash';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return RestoreGrants::allows(Filament::auth()->user());
    }

    public function table(Table $table): Table
    {
        $contracts = fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all();

        return $this->binTable($table, [
            SelectFilter::make('contract')->label('Contract')->options($contracts)
                ->default(fn () => array_key_first($contracts()))
                ->selectablePlaceholder(false)->query(fn (Builder $query): Builder => $query),
        ]);
    }

    /** @return list<Action> */
    protected function extraBinActions(): array
    {
        return [$this->rebuildAction()];
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [$this->clientRestoreAction(), $this->archiveAction(), $this->restoreArchiveAction()];
    }

    protected function binTypes(): array
    {
        return RecycleBin::TYPES;
    }

    protected function bindContract(): bool
    {
        $contract = StaffContracts::find($this->tableFilters['contract']['value'] ?? null);

        if ($contract === null) {
            return false;
        }

        app(ContractContext::class)->set($contract);

        return true;
    }

    protected function mayRestore(): bool
    {
        return static::canAccess();
    }

    protected function restoreRecord(Model $record): void
    {
        app(RecycleBin::class)->restoreAsStaff($record::class, (int) $record->getKey(), $this->staff());
    }

    protected function codeGuard(): string
    {
        return StaffRoles::GUARD;
    }

    private function staff(): Staff
    {
        $staff = Auth::guard(StaffRoles::GUARD)->user();
        abort_unless($staff instanceof Staff, 403);

        return $staff;
    }

    private function rebuildAction(): Action
    {
        return Action::make('rebuild')
            ->label('Rebuild from audit')
            ->icon('heroicon-m-clock')
            ->color('gray')
            ->visible(fn (): bool => $this->mayRestore())
            ->modalHeading('Rebuild from audit')
            ->modalDescription('Sets the fields history can safely rebuild back to how they were at the time you pick. It is a new change in the audit log. Nothing in the history is edited.')
            ->modalSubmitActionLabel('Rebuild')
            ->schema([
                Select::make('as_of')->label('As it was at')->required()->live()
                    ->options(function (Model $record): array {
                        $this->bindContract();

                        return $record->audits()->orderByDesc('id')->get() // @phpstan-ignore method.notFound
                            ->mapWithKeys(fn ($audit): array => [
                                $audit->created_at->utc()->format('Y-m-d H:i:s') => $audit->created_at->timezone('Australia/Sydney')->format('d M Y, g:i:s a').' ('.$audit->event.')',
                            ])->all();
                    }),
                Text::make(fn (Get $get, Model $record): HtmlString => $this->preview($record, $get('as_of'))),
                Outcome::codeField(fn (): bool => true),
            ])
            ->action(function (Model $record, array $data): void {
                $asOf = Carbon::parse((string) $data['as_of'], 'UTC');

                if (Outcome::confirmCode(RecycleBin::REBUILD_AUDIT, RecycleBin::target($record), $data['code'] ?? null)) {
                    Outcome::run(fn () => app(RecycleBin::class)->rebuildFromAudit($record::class, (int) $record->getKey(), $asOf, $this->staff()), 'Rebuilt from audit');
                }
            });
    }

    private function preview(Model $record, mixed $asOf): HtmlString
    {
        if (blank($asOf)) {
            return new HtmlString('Pick a time to see what would change.');
        }

        try {
            $changes = app(RecycleBin::class)->previewRebuild($record::class, (int) $record->getKey(), Carbon::parse((string) $asOf, 'UTC'), $this->staff());
        } catch (RestoreRefused $refused) {
            return new HtmlString(e($refused->getMessage()));
        }

        if ($changes === []) {
            return new HtmlString('Nothing would change: the record already matches.');
        }

        return new HtmlString(collect($changes)->map(fn (array $pair, string $field): string => e($field).': '.e((string) $pair[0]).' becomes '.e((string) $pair[1]))->implode('<br>'));
    }

    private function clientRestoreAction(): Action
    {
        return Action::make('clientRestore')
            ->label('Client restore')
            ->icon('heroicon-m-user-circle')
            ->color('gray')
            ->visible(fn (): bool => PanelAccess::isActiveSuperAdmin(Filament::auth()->user()))
            ->modalHeading('Allow a client to restore')
            ->modalDescription('Lets the contract’s main admin restore deleted records in their own contract, each with a fresh code of their own. Super admins only.')
            ->schema([
                Select::make('contract_id')->label('Contract')->required()->searchable()
                    ->options(fn (): array => StaffContracts::query()->orderBy('name')->pluck('name', 'id')->all()),
                Toggle::make('allowed')->label('Allow restore')->default(true),
                Outcome::codeField(fn (): bool => true),
            ])
            ->action(function (array $data): void {
                $contract = StaffContracts::find($data['contract_id'] ?? null);
                $admin = $contract === null ? null : app(ContractContext::class)->run($contract, fn () => Membership::query()
                    ->where('is_main_admin', true)->whereNull('deactivated_at')->first());

                if ($admin === null) {
                    Notification::make()->danger()->title('Not changed')->body('This contract has no active main admin.')->persistent()->send();

                    return;
                }

                if (Outcome::confirmCode(RestoreGrants::STEP_UP_CLIENT, $admin->getKey(), $data['code'] ?? null)) {
                    Outcome::run(fn () => app(RestoreGrants::class)->setClientRestore($admin, (bool) ($data['allowed'] ?? false), $this->staff()), 'Client restore changed');
                }
            });
    }

    private function archiveAction(): Action
    {
        return Action::make('archiveContract')
            ->label('Archive a contract')
            ->icon('heroicon-m-archive-box')
            ->color('danger')
            ->visible(fn (): bool => $this->mayRestore())
            ->modalHeading('Archive a contract')
            ->modalDescription('The contract and its data are hidden and its people can no longer sign in. Nothing is removed, and you can restore it.')
            ->schema([
                Select::make('contract_id')->label('Contract')->required()->searchable()
                    ->options(fn (): array => StaffContracts::query()->where('status', '!=', ContractStatus::Archived->value)->orderBy('name')->pluck('name', 'id')->all()),
                Outcome::codeField(fn (): bool => true),
            ])
            ->action(fn (array $data) => $this->changeContract($data, RecycleBin::DELETE_CONTRACT, 'Contract archived', fn (RecycleBin $bin, Contract $contract) => $bin->archiveContract($contract, $this->staff())));
    }

    private function restoreArchiveAction(): Action
    {
        return Action::make('restoreArchivedContract')
            ->label('Restore an archived contract')
            ->icon('heroicon-m-arrow-uturn-left')
            ->color('gray')
            ->visible(fn (): bool => $this->mayRestore())
            ->modalHeading('Restore an archived contract')
            ->modalDescription('The contract comes back in the status it had before it was archived.')
            ->schema([
                Select::make('contract_id')->label('Archived contract')->required()->searchable()
                    ->options(fn (): array => StaffContracts::query()->where('status', ContractStatus::Archived->value)->orderBy('name')->pluck('name', 'id')->all()),
                Outcome::codeField(fn (): bool => true),
            ])
            ->action(fn (array $data) => $this->changeContract($data, RecycleBin::RESTORE_ARCHIVE, 'Contract restored', fn (RecycleBin $bin, Contract $contract) => $bin->restoreArchivedContract($contract, $this->staff())));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  \Closure(RecycleBin, Contract): void  $change
     */
    private function changeContract(array $data, string $action, string $success, \Closure $change): void
    {
        $contract = StaffContracts::find($data['contract_id'] ?? null);

        if ($contract === null || ! Outcome::confirmCode($action, RecycleBin::target($contract), $data['code'] ?? null)) {
            return;
        }

        Outcome::run(fn () => $change(app(RecycleBin::class), $contract), $success);
    }
}
