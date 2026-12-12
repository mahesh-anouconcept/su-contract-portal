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
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Livewire\Component;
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

    protected static string|UnitEnum|null $navigationGroup = 'Manage';

    protected static ?string $navigationLabel = 'Products';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?int $navigationSort = 3;

    protected static bool $isGloballySearchable = false;

    /** Figma 18:264 cards: 12 px radius, 20 px padding, a 15/22 heading without a divider, 13 px labels, 12 px helper text. */
    private const CARD = '[&_.fi-section]:!rounded-xl [&_.fi-section]:!shadow-none [&_.fi-section-header]:!border-0 [&_.fi-section-content-ctn]:!border-t-0 [&_.fi-section-header]:!px-5 [&_.fi-section-header]:!pb-0 [&_.fi-section-header]:!pt-5 [&_.fi-section-header-heading]:!text-[15px] [&_.fi-section-header-heading]:!leading-[22px] [&_.fi-section-header-heading]:!tracking-[-0.1px] [&_.fi-section-content]:!p-5 [&_.fi-section-has-header_.fi-section-content]:!pt-3.5 [&_.fi-fo-field-label-content]:!text-[13px] [&_.fi-fo-field-label-content]:!leading-[18px] [&_.fi-sc-text]:!text-xs [&_.fi-sc-text]:!leading-4 [&_.fi-sc-text]:!font-medium [&_.fi-sc-text]:!text-[#667085]';

    public const STATUSES = ['published' => 'Active', 'draft' => 'Draft'];

    #[Override]
    public static function form(Schema $schema): Schema
    {
        $edit = fn (string $operation): bool => $operation === 'edit';

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 13])->gridContainer()->schema([
                Group::make([
                    Section::make()->schema([
                        TextInput::make('name')->label('Title')->required()->maxLength(255)
                            ->helperText('Shown to staff in every contract shop.'),
                        Textarea::make('description')->label('Description')->rows(4)->maxLength(5000)
                            ->helperText('Plain text. It shows as typed in the shop.'),
                    ])->extraAttributes(['data-test' => 'product-title', 'class' => self::CARD]),
                    View::make('filament.staff.products.media')->visible($edit),
                    View::make('filament.staff.products.options')->visible($edit),
                    View::make('filament.staff.products.variants')->visible($edit),
                    View::make('filament.staff.products.price')->visible($edit),
                ])->columnSpan(['lg' => 9])->extraAttributes(['class' => 'flex flex-col gap-5']),
                Group::make([
                    Section::make('Status')->schema([
                        Select::make('status')->label('Product status')->options(self::STATUSES)->required()->default('draft')->native(false)
                            ->helperText('Active products can be added to contracts. Draft products are hidden everywhere. Archived products stay on past orders.'),
                        Select::make('product_type_id')->label('Product type')->required()->native(false)
                            ->options(fn (): array => ProductType::query()->orderBy('name')->pluck('name', 'id')->all()),
                        Actions::make([self::archiveAction()->visible($edit)->link()])
                            ->visible($edit),
                    ])->extraAttributes(['data-test' => 'product-status', 'class' => self::CARD]),
                    Section::make('Product groups')->schema([
                        Select::make('collection_ids')->hiddenLabel()->multiple()->preload()->native(false)->placeholder('Add to a group…')
                            ->options(fn (): array => self::collectionOptions())
                            ->helperText('Groups sort the shop and drive allowance rules, e.g. “2 tops a year”.'),
                    ])->extraAttributes(['data-test' => 'product-groups', 'class' => self::CARD]),
                    View::make('filament.staff.products.contracts')->visible(fn (string $operation, Component $livewire): bool => $operation === 'edit' && $livewire instanceof EditProduct && $livewire->screen()->contracts() !== []),
                    View::make('filament.staff.products.decoration')->visible($edit),
                    View::make('filament.staff.products.recent')->visible($edit),
                ])->columnSpan(['lg' => 4])->extraAttributes(['class' => 'flex flex-col gap-5']),
            ]),
        ]);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return ProductList::table($table);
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
            ->action(function (Product $record, Component $livewire): void {
                if (Outcome::run(fn () => app(ProductWrites::class)->archive($record), 'Product archived') && $livewire instanceof EditProduct) {
                    $livewire->redirect(self::getUrl());
                }
            });
    }

    /** @return array<int, string> */
    public static function groupOptions(): array
    {
        return self::collectionOptions();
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
