<?php

namespace App\Filament\Staff\Resources\Products;

use App\Filament\Outcome;
use App\Filament\Staff\Resources\Products\Pages\CreateProduct;
use App\Filament\Staff\Resources\Products\Pages\EditProduct;
use App\Filament\Staff\Resources\Products\Pages\ListProducts;
use App\Filament\Staff\Resources\Products\RelationManagers\ImagesRelationManager;
use App\Filament\Staff\Resources\Products\RelationManagers\VariantsRelationManager;
use App\Lunar\Models\Product;
use App\Lunar\Staff\ProductWrites;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Lunar\Models\Collection;
use Lunar\Models\ProductType;
use Override;
use UnitEnum;

/**
 * Staff products: name, description, status, type and collections, with tabs for variants and
 * images. Every save and archive goes through App\Lunar\Staff\ProductWrites (permission check,
 * validation, audit); these screens only collect input and show the outcome.
 */
class ProductResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $slug = 'catalogue-products';

    protected static ?string $modelLabel = 'product';

    protected static string|UnitEnum|null $navigationGroup = 'Catalogue';

    protected static ?string $navigationLabel = 'Products';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?int $navigationSort = 1;

    protected static bool $isGloballySearchable = false;

    public const STATUSES = ['draft' => 'Draft (hidden from clients)', 'published' => 'Published'];

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Product')->schema([
                TextInput::make('name')->label('Name')->required()->maxLength(255),
                Textarea::make('description')->label('Description')->rows(4)->maxLength(5000),
                Select::make('status')->label('Status')->options(self::STATUSES)->required()->default('draft')
                    ->helperText('Clients only see published products that their contract includes.'),
                Select::make('product_type_id')->label('Product type')->required()
                    ->options(fn (): array => ProductType::query()->orderBy('name')->pluck('name', 'id')->all()),
                Select::make('collection_ids')->label('Collections')->multiple()->preload()
                    ->options(fn (): array => self::collectionOptions()),
            ])->columns(['md' => 2])->columnSpanFull(),
        ]);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        $locale = app()->getLocale();

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('variants')->orderByDesc('id'))
            ->columns([
                TextColumn::make('name')->label('Name')
                    ->state(fn (Product $record): string => (string) ($record->translateAttribute('name') ?? "Product {$record->getKey()}"))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereLike("attribute_data->name->value->{$locale}", '%'.addcslashes($search, '\\%_').'%')),
                TextColumn::make('status')->label('Status')->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst($state))
                    ->color(fn (string $state): string => $state === 'published' ? 'success' : 'gray'),
                TextColumn::make('variants_count')->label('Variants')->numeric(),
            ])
            ->emptyStateHeading('No products yet')
            ->emptyStateDescription('Add a product, then its variants and images.')
            ->recordActions([
                EditAction::make()->label('Edit'),
                self::archiveAction(),
            ]);
    }

    public static function archiveAction(): Action
    {
        return Action::make('archive')
            ->label('Archive')
            ->icon('heroicon-m-archive-box')
            ->color('danger')
            ->authorize('delete')
            ->requiresConfirmation()
            ->modalHeading('Archive this product?')
            ->modalDescription('Contracts stop selling it straight away. Its prices, images and history are kept.')
            ->modalSubmitActionLabel('Archive')
            ->action(fn (Product $record) => Outcome::run(fn () => app(ProductWrites::class)->archive($record), 'Product archived'));
    }

    /** @return array<int, string> */
    private static function collectionOptions(): array
    {
        $options = [];

        foreach (Collection::query()->get() as $collection) {
            if ($collection instanceof Collection) {
                $options[(int) $collection->getKey()] = (string) ($collection->translateAttribute('name') ?? "Collection {$collection->getKey()}");
            }
        }

        return $options;
    }

    /** @return array<class-string<RelationManager>> */
    #[Override]
    public static function getRelations(): array
    {
        return [VariantsRelationManager::class, ImagesRelationManager::class];
    }

    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
            'create' => CreateProduct::route('/create'),
            'edit' => EditProduct::route('/{record}/edit'),
        ];
    }
}
