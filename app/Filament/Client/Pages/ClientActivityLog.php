<?php

namespace App\Filament\Client\Pages;

use App\Audit\ActivityLog;
use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Models\Audit;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Override;

/**
 * What the people below you did, and when (`activity.view`; see down, never sideways). The list is
 * ActivityLog::forClient: the contract's own audit rows, written by people below the viewer. It shows
 * who, what, when and which record, and nothing else: no before and after values, addresses, browser
 * or page address. Staff and system rows never appear.
 */
class ClientActivityLog extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'activity';

    protected static ?string $title = 'Team activity';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clock';

    protected static ?int $navigationSort = 18;

    protected ?string $subheading = 'What the people in your team did, newest first.';

    public static function canAccess(): bool
    {
        $access = app(ClientAccess::class);
        $me = $access->current();

        return $me !== null && $me->isActive() && $access->can($me, ClientPermissions::VIEW_ACTIVITY);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(ActivityLog::class)->forClient(app(ClientAccess::class)->current()))
            ->paginated([20])
            ->defaultPaginationPageOption(20)
            ->columns([
                TextColumn::make('created_at')->label('When')->formatStateUsing(fn (Carbon $state): string => $state->timezone('Australia/Sydney')->format('d/m/Y H:i')),
                TextColumn::make('who')->label('Who')->state(fn (Audit $record): string => ActivityLog::actorName($record)),
                TextColumn::make('what')->label('What')->state(fn (Audit $record): string => ActivityLog::eventLabel($record)),
                TextColumn::make('record')->label('Record')->state(fn (Audit $record): string => ActivityLog::recordLabel($record)),
            ])
            ->emptyStateHeading('No activity to show')
            ->emptyStateDescription('What your team does appears here.');
    }
}
