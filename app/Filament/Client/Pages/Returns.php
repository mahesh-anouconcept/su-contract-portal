<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Models\OrderReturn;
use App\Returns\ReturnViews;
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
use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * Returns: the person's own returns, and (for a person who sees their team's orders or may ask for
 * returns for them) the team's. Every list starts at ReturnViews, inside the person's contract, so a
 * return of an order the person cannot see is never listed. A return waiting for staff can't be
 * changed here; a faulty item after the window is a call to Southern Uniforms.
 */
class Returns extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'returns';

    protected static ?string $title = 'Returns';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-uturn-left';

    protected static ?int $navigationSort = 4;

    protected ?string $subheading = 'Items you asked to return, and your team’s. For a faulty item after the return window, contact Southern Uniforms.';

    public static function canAccess(): bool
    {
        return (bool) app(ClientAccess::class)->current()?->isActive();
    }

    public function boot(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                $me = app(ClientAccess::class)->current();
                $views = app(ReturnViews::class);

                return OrderReturn::query()->where(fn (Builder $any) => $any
                    ->whereIn('id', $views->mine($me)->select('order_returns.id'))
                    ->orWhereIn('id', $views->team($me)->select('order_returns.id')));
            })
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('rma')->label('Return')->sortable(),
                TextColumn::make('order_id')->label('Order')->prefix('#'),
                TextColumn::make('kind')->label('Why')->state(fn (OrderReturn $record): string => $record->kindLabel()),
                TextColumn::make('status')->label('Status')->badge()->color(fn (string $state, OrderReturn $record): string => $record->statusColor())->state(fn (OrderReturn $record): string => $record->statusLabel()),
                TextColumn::make('created_at')->label('Requested')->dateTime('j M Y', 'Australia/Sydney')->sortable(),
            ])
            ->filters([
                SelectFilter::make('scope')->label('Show')->options(['mine' => 'My returns', 'team' => 'My team’s returns'])
                    ->query(function (Builder $query, array $data): Builder {
                        $me = app(ClientAccess::class)->current();
                        $views = app(ReturnViews::class);

                        return match ($data['value'] ?? null) {
                            'mine' => $query->whereIn('id', $views->mine($me)->select('order_returns.id')),
                            'team' => $query->whereIn('id', $views->team($me)->select('order_returns.id')),
                            default => $query,
                        };
                    }),
            ])
            ->emptyStateHeading('No returns yet')
            ->emptyStateDescription('Open My orders and choose “Return items” on an order that has shipped.')
            ->recordActions([
                Action::make('slip')->label('Slip')->icon('heroicon-m-printer')->color('gray')
                    ->url(fn (OrderReturn $record): string => ReturnSlip::getUrl(['return' => $record->id])),
            ]);
    }
}
