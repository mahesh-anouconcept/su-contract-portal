<?php

namespace App\Filament\Staff\Resources\Products\RelationManagers;

use App\Filament\Outcome;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\StockWrites;
use App\Lunar\Staff\VariantWrites;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Lunar\Models\ProductOptionValue;
use Override;

/** The variants (sizes, colours, SKUs) and stock counts of one product. Writes go through VariantWrites and StockWrites. */
class VariantsRelationManager extends RelationManager
{
    protected static string $relationship = 'variants';

    protected static ?string $title = 'Variants and stock';

    #[Override]
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('sku')->label('SKU')->required()->maxLength(255),
            Toggle::make('tracks_stock')->label('Portal tracks stock')
                ->helperText('Set the count first. Off: the warehouse holds the stock and clients never see a count. On: checkout takes units off the count and cancels and returns add them back.'),
            Toggle::make('unavailable')->label('Unavailable')
                ->helperText('Clients cannot order this size while it is on. Turn it off to sell it again.'),
            Select::make('option_value_ids')->label('Options (size, colour)')->multiple()->preload()
                ->options(fn (): array => self::valueNames(ProductOptionValue::query()->get())),
        ]);
    }

    #[Override]
    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('values')->orderBy('id'))
            ->columns([
                TextColumn::make('sku')->label('SKU')->searchable(),
                TextColumn::make('options')->label('Options')
                    ->state(fn (ProductVariant $record): string => implode(', ', self::valueNames($record->values))),
                TextColumn::make('stock')->label('Stock count')->numeric(),
                TextColumn::make('selling')->label('Selling')
                    ->state(fn (ProductVariant $record): string => $record->isWithdrawn() ? 'Unavailable' : ($record->tracksStock() ? 'Portal tracks stock' : 'Warehouse holds stock'))
                    ->badge()->color(fn (string $state): string => $state === 'Unavailable' ? 'danger' : 'gray'),
            ])
            ->headerActions([
                CreateAction::make()->label('Add variant')->authorize('create')
                    ->using(fn (array $data): Model => Outcome::saving(fn () => app(VariantWrites::class)->create($this->product(), $data), 'Variant not added')),
            ])
            ->recordActions([
                EditAction::make()->label('Edit')
                    ->fillForm(fn (ProductVariant $record): array => [
                        'sku' => $record->sku,
                        'tracks_stock' => $record->tracksStock(),
                        'unavailable' => $record->isWithdrawn(),
                        'option_value_ids' => $record->values->pluck('id')->all(),
                    ])
                    ->using(fn (ProductVariant $record, array $data): Model => Outcome::saving(fn () => app(VariantWrites::class)->update($record, $data), 'Variant not changed')),
                $this->stockAction(),
                Action::make('archive')->label('Archive')->icon('heroicon-m-archive-box')->color('danger')
                    ->authorize('delete')->requiresConfirmation()
                    ->modalDescription('Contracts stop selling this variant straight away. Its prices and history are kept.')
                    ->action(fn (ProductVariant $record) => Outcome::run(fn () => app(VariantWrites::class)->archive($record), 'Variant archived')),
            ]);
    }

    /**
     * @param  iterable<mixed>  $values
     * @return array<int, string>
     */
    private static function valueNames(iterable $values): array
    {
        $names = [];

        foreach ($values as $value) {
            if ($value instanceof ProductOptionValue) {
                $names[(int) $value->getKey()] = (string) $value->translate('name');
            }
        }

        return $names;
    }

    private function stockAction(): Action
    {
        return Action::make('setStock')->label('Set stock')->icon('heroicon-m-calculator')
            ->visible(fn (): bool => Gate::allows('Update:ProductStock'))
            ->modalHeading(fn (ProductVariant $record): string => "Set stock for {$record->sku}")
            ->modalDescription(fn (ProductVariant $record): string => "Current count: {$record->stock}. The change is recorded with your reason.")
            ->fillForm(fn (ProductVariant $record): array => ['quantity' => $record->stock])
            ->schema([
                TextInput::make('quantity')->label('New count')->numeric()->integer()->minValue(0)->maxValue(StockWrites::MAX_QUANTITY)->required(),
                TextInput::make('reason')->label('Reason')->required()->minLength(3)->maxLength(200),
            ])
            ->action(fn (ProductVariant $record, array $data) => Outcome::run(
                fn () => app(StockWrites::class)->set($record, $data['quantity'], (string) $data['reason']),
                'Stock count saved',
            ));
    }

    private function product(): Product
    {
        $product = $this->getOwnerRecord();
        abort_unless($product instanceof Product, 404);

        return $product;
    }
}
