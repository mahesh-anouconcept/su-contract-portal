<?php

namespace App\Filament\Client\Pages;

use App\Auth\ClientAccess;
use App\Auth\ClientPermissions;
use App\Enums\OrderState;
use App\Filament\Concerns\RequestsReturns;
use App\Filament\Exports\PrepareContractExport;
use App\Filament\Exports\TeamOrderExporter;
use App\Filament\OrderScreens;
use App\Models\Account;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\OrderSummary;
use App\Orders\OrderViews;
use App\Returns\ReturnRequests;
use App\Support\ContractContext;
use BackedEnum;
use Filament\Actions\ExportAction;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Override;

/**
 * Team orders: orders placed by, or for, the people this person may see (see down, never sideways),
 * with filters and a CSV export. The list and the export use the same query (OrderViews::team),
 * and the export job runs inside the contract as the person who started it.
 */
class TeamOrders extends Page implements HasTable
{
    use InteractsWithTable;
    use RequestsReturns;

    protected static ?string $slug = 'team-orders';

    protected static ?string $title = 'Team orders';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?int $navigationSort = 11;

    protected ?string $subheading = 'Orders placed by, or for, people in your team.';

    public static function canAccess(): bool
    {
        $access = app(ClientAccess::class);
        $me = $access->current();

        return $me !== null && $me->isActive() && $access->can($me, ClientPermissions::VIEW_ORDERS);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(OrderViews::class)->team(app(ClientAccess::class)->current())->with(['buyer.user', 'wearer.user', 'wearer.account']))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('order_id')->label('Order')->prefix('#')->sortable(),
                TextColumn::make('created_at')->label('Date')->dateTime('j M Y', 'Australia/Sydney')->sortable(),
                TextColumn::make('state')->label('Status')->badge()->color(fn (OrderState $state): string => $state->color())->formatStateUsing(fn (OrderState $state): string => $state->label()),
                TextColumn::make('buyer.user.name')->label('Placed by'),
                TextColumn::make('wearer.user.name')->label('For'),
                TextColumn::make('wearer.account.name')->label('Branch'),
                TextColumn::make('employer_total_cents')->label('Employer pays')->formatStateUsing(fn (int $state): string => OrderSummary::dollars($state)),
                TextColumn::make('card_total_cents')->label('Paid by card')->formatStateUsing(fn (int $state): string => OrderSummary::dollars($state)),
            ])
            ->filters([
                SelectFilter::make('person')->label('Person')->options(fn (): array => $this->people())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where(fn (Builder $one) => $one->where('buyer_membership_id', (int) $data['value'])->orWhere('wearer_membership_id', (int) $data['value']))
                        : $query),
                SelectFilter::make('branch')->label('Branch')->options(fn (): array => $this->branches())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('wearer', fn (Builder $wearer) => $wearer->where('account_id', (int) $data['value']))
                        : $query),
                SelectFilter::make('state')->label('Status')->options(collect(OrderState::cases())->mapWithKeys(fn (OrderState $state): array => [$state->value => $state->label()])->all()),
                Filter::make('dates')->label('Date')
                    ->schema([DatePicker::make('from')->label('From'), DatePicker::make('until')->label('Until')])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when(filled($data['from'] ?? null), fn (Builder $q) => $q->where('created_at', '>=', Carbon::parse($data['from'], 'Australia/Sydney')->startOfDay()->utc()))
                        ->when(filled($data['until'] ?? null), fn (Builder $q) => $q->where('created_at', '<=', Carbon::parse($data['until'], 'Australia/Sydney')->endOfDay()->utc()))),
            ])
            ->emptyStateHeading('No team orders yet')
            ->recordActions([OrderScreens::viewAction(), $this->returnAction(
                fn (OrderDetail $record): int => $record->order_id,
                fn (): Membership => app(ClientAccess::class)->current() ?? throw new AuthorizationException,
                fn (OrderDetail $record): bool => ($me = app(ClientAccess::class)->current()) !== null && app(ReturnRequests::class)->mayRequest($me, $record),
                false,
            )])
            ->headerActions([
                ExportAction::make()
                    ->exporter(TeamOrderExporter::class)
                    ->job(PrepareContractExport::class)
                    ->formats([ExportFormat::Csv])
                    ->options(fn (): array => ['contract_id' => app(ContractContext::class)->id(), 'permission' => ClientPermissions::VIEW_ORDERS]),
            ]);
    }

    /** @return array<int, string> the people this person may see, by name */
    private function people(): array
    {
        $ids = app(OrderViews::class)->visibleIds(app(ClientAccess::class)->current(), ClientPermissions::VIEW_ORDERS);

        return Membership::query()->with('user')->whereKey($ids)->get()
            ->mapWithKeys(fn (Membership $person): array => [$person->getKey() => (string) $person->user?->name])->sort()->all();
    }

    /** @return array<int, string> the branches of the people this person may see */
    private function branches(): array
    {
        $ids = app(OrderViews::class)->visibleIds(app(ClientAccess::class)->current(), ClientPermissions::VIEW_ORDERS);

        return Account::query()->whereIn('id', Membership::query()->whereKey($ids)->select('account_id'))->orderBy('name')->pluck('name', 'id')->all();
    }
}
