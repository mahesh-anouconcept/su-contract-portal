<?php

namespace App\Filament\Client\Pages;

use App\Auth\ActingOnBehalf;
use App\Auth\ClientAccess;
use App\Filament\Concerns\ListsRecycleBin;
use App\Models\Membership;
use App\Restore\RecycleBin;
use App\Support\ContractContext;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The client recycle bin: only the contract's main admin who Southern Uniforms allowed to restore
 * sees it, and only this contract's records. The contract comes from the signed-in membership
 * (ClientPanelAccess), never from the page.
 */
class RecycleBinPage extends Page implements HasTable
{
    use InteractsWithTable;
    use ListsRecycleBin;

    protected static ?string $slug = 'recycle-bin';

    protected static ?string $title = 'Recycle bin';

    protected static ?string $navigationLabel = 'Recycle bin';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-trash';

    protected static ?int $navigationSort = 90;

    public static function canAccess(): bool
    {
        $actor = app(ClientAccess::class)->current();

        return ! ActingOnBehalf::active() && $actor !== null && $actor->isActive() && $actor->is_main_admin && $actor->can_restore;
    }

    public function table(Table $table): Table
    {
        return $this->binTable($table);
    }

    protected function binTypes(): array
    {
        return RecycleBin::clientTypes();
    }

    protected function bindContract(): bool
    {
        return static::canAccess() && app(ContractContext::class)->has();
    }

    protected function mayRestore(): bool
    {
        return static::canAccess();
    }

    protected function restoreRecord(Model $record): void
    {
        $actor = app(ClientAccess::class)->current();
        abort_unless($actor instanceof Membership, 403);

        app(RecycleBin::class)->restoreAsClient($record::class, (int) $record->getKey(), $actor);
    }

    protected function codeGuard(): string
    {
        return ClientAccess::GUARD;
    }
}
