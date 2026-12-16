<?php

namespace App\Filament\Staff\Pages;

use App\Allowances\StaffActor;
use App\Enums\OrderState;
use App\Filament\Outcome;
use App\Filament\Staff\Support\ContractArea;
use App\Models\ShipStationDispatch;
use App\Models\ShipStationSyncState;
use App\Orders\StaffOrderReader;
use App\Shipping\ShipStationOrderLookup;
use App\Shipping\ShipStationOrders;
use App\Shipping\ShipStationSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Override;
use UnitEnum;

/**
 * Orders on their way to ShipStation: the ones waiting or failed, when shipments were last read, and
 * shipments that need a person. Read only through ShipStationOrderLookup, limited to the contracts the
 * signed-in staff member may see. "Send again" needs `Resend:Shipment` and is checked again by the service.
 */
class DispatchPage extends Page implements HasTable
{
    use ChecksDeskAccess;
    use InteractsWithTable;
    use StaffAllowanceActor;

    public const PERMISSION = 'ViewAny:Shipment';

    protected static ?string $slug = 'dispatch';

    protected static ?string $title = 'Dispatch';

    protected static string|UnitEnum|null $navigationGroup = 'Work';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-truck';

    protected static ?int $navigationSort = 5;

    public static function canAccess(): bool
    {
        return StaffActor::allows(Filament::auth()->user(), self::PERMISSION);
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $state = ShipStationSyncState::shipments();
        $waiting = app(StaffOrderReader::class)->orders()->where('order_details.state', OrderState::Approved->value)->count();
        $attention = app(ShipStationOrderLookup::class)->shipmentsNeedingAttention()->orderByDesc('id')->limit(20)->get();
        $ready = app(ShipStationSettings::class)->isReady();

        return $schema->components([
            Section::make('Status')->schema([
                Text::make($ready ? 'ShipStation is connected.' : 'ShipStation is not set up yet. Orders wait until the super admin saves the API key, secret and store id.'),
                Text::make("Approved orders waiting to be sent: {$waiting}"),
                Text::make('Shipments last read: '.($state->last_success_at?->timezone('Australia/Sydney')->format('j M Y g:ia') ?? 'never')),
                ...($state->last_error === null ? [] : [Text::make('Last problem: '.$state->last_error)]),
            ]),
            ...($attention->isEmpty() ? [] : [Section::make('Shipments that need a person')->schema(
                $attention->map(fn ($shipment) => Text::make("Order #{$shipment->order_id}, ShipStation shipment {$shipment->shipstation_shipment_id}: ".($shipment->voided_at !== null ? 'voided after it was processed (still counted as shipped)' : (string) $shipment->problem)))->all(),
            )]),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => app(ShipStationOrderLookup::class)->dispatches())
            ->defaultSort('id', 'desc')
            ->paginated([20])
            ->defaultPaginationPageOption(20)
            ->columns([
                TextColumn::make('contract.name')->label('Contract'),
                TextColumn::make('order_id')->label('Order')->prefix('#')->sortable()
                    ->url(fn (ShipStationDispatch $record): string => OrderDeskRecord::getUrl(['contract' => ContractArea::slugOf($record->contract_id), 'orderId' => $record->order_id])),
                TextColumn::make('status')->label('Status')->badge()->color(fn (string $state): string => $state === ShipStationDispatch::FAILED ? 'danger' : ($state === ShipStationDispatch::SENT ? 'success' : 'gray')),
                TextColumn::make('attempts')->label('Tries'),
                TextColumn::make('last_error')->label('Problem')->placeholder('—'),
                TextColumn::make('sent_at')->label('Sent')->dateTime('j M Y g:ia', 'Australia/Sydney')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('status')->label('Status')->options([
                    ShipStationDispatch::PENDING => 'Waiting', ShipStationDispatch::FAILED => 'Failed', ShipStationDispatch::SENT => 'Sent',
                ]),
            ])
            ->recordActions([
                Action::make('resend')->label('Send again')->icon('heroicon-m-arrow-path')->color('gray')->requiresConfirmation()
                    ->modalDescription('Sends this order to ShipStation again. ShipStation updates the same order, so it is never doubled.')
                    ->visible(fn (): bool => StaffActor::allows(Filament::auth()->user(), ShipStationOrders::RESEND_PERMISSION))
                    ->action(fn (ShipStationDispatch $record) => Outcome::run(
                        fn () => app(ShipStationOrders::class)->resend($record->id, self::actor()),
                        'Sent to ShipStation',
                    )),
            ])
            ->emptyStateHeading('Nothing to dispatch')
            ->emptyStateDescription('Orders appear here once they are approved and picked up for ShipStation.');
    }
}
