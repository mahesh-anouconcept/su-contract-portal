<?php

namespace App\Filament\Staff\Resources\Products;

use App\Filament\Outcome;
use App\Lunar\Models\Media;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\Cents;
use App\Lunar\Staff\ProductWrites;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\Select;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Lunar\Models\Collection as ProductGroup;

/**
 * The product list: thumbnail, name and SKU, group, base price range, stock and status, with bulk
 * actions to set the status, add to a group and archive. Each product is saved through
 * App\Lunar\Staff\ProductWrites (permission, validation, one audit row each); all of a bulk action
 * is saved in one transaction, so it applies to every chosen product or to none.
 */
final class ProductList
{
    public static function table(Table $table): Table
    {
        $locale = app()->getLocale();

        return $table
            ->extraAttributes(['class' => '[&_th]:!bg-[#fbfbfc] [&_th]:!text-xs [&_th]:!font-medium [&_th]:!leading-4 [&_th]:!text-[#475467] [&_.fi-ta-header-cell-label]:!text-xs [&_.fi-ta-header-cell-label]:!font-medium [&_.fi-ta-header-cell-label]:!text-[#475467] [&_.fi-ta-text-item]:!text-[13px]'])
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['variants', 'collections', 'media'])->orderByDesc('id'))
            ->columns([
                ViewColumn::make('name')->label('Product')->view('filament.staff.products.list-name')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $query) use ($locale, $search): void {
                        $pattern = '%'.addcslashes($search, '\\%_').'%';
                        $query->whereLike("attribute_data->name->value->{$locale}", $pattern)
                            ->orWhereIn('id', ProductVariant::query()->whereLike('sku', $pattern)->select('product_id')->toBase());
                    })),
                TextColumn::make('groups')->label('Group')->badge()->color('gray')
                    ->state(fn (Product $record): array => array_map(fn (ProductGroup $group): string => (string) $group->translateAttribute('name'), self::groupsOf($record))),
                TextColumn::make('price')->label('Base price')->alignEnd()
                    ->state(fn (Product $record): string => self::priceRange($record))->color('gray'),
                TextColumn::make('stock')->label('Stock')->alignEnd()
                    ->state(fn (Product $record): string => self::variantsOf($record) === [] ? '—' : number_format(array_sum(array_map(fn (ProductVariant $variant): int => (int) $variant->stock, self::variantsOf($record)))).' in stock')
                    ->color(fn (Product $record): string => array_filter(self::variantsOf($record), fn (ProductVariant $variant): bool => $variant->tracksStock() && $variant->stock < ProductScreen::LOW_STOCK_BELOW) !== [] ? 'warning' : 'gray'),
                TextColumn::make('status')->label('Status')->badge()
                    ->state(fn (Product $record): string => $record->trashed() ? 'archived' : $record->status)
                    ->formatStateUsing(fn (string $state): string => ['published' => 'Active', 'draft' => 'Draft', 'archived' => 'Archived'][$state] ?? ucfirst($state))
                    ->color(fn (string $state): string => ['published' => 'success', 'archived' => 'danger'][$state] ?? 'gray'),
            ])
            ->recordUrl(fn (Product $record): ?string => $record->trashed() ? null : ProductResource::getUrl('edit', ['record' => $record]))
            ->recordActions([self::archiveRow()])
            ->toolbarActions([BulkActionGroup::make([self::setStatus(), self::addToGroup(), self::archive()])])
            ->emptyStateHeading('No products yet')
            ->emptyStateDescription('Add a product, then its variants and images.');
    }

    private static function priceRange(Product $product): string
    {
        $prices = array_values(array_filter(array_map(fn (ProductVariant $variant): ?int => $variant->basePriceCents(), self::variantsOf($product))));

        if ($prices === []) {
            return '—';
        }

        return min($prices) === max($prices) ? Cents::format(min($prices)) : Cents::format(min($prices)).' – '.Cents::format(max($prices));
    }

    /** @return list<ProductVariant> */
    public static function variantsOf(Product $product): array
    {
        return array_values(array_filter($product->variants->all(), fn (mixed $variant): bool => $variant instanceof ProductVariant));
    }

    /** @return list<ProductGroup> */
    private static function groupsOf(Product $product): array
    {
        return array_values(array_filter($product->collections->all(), fn (mixed $group): bool => $group instanceof ProductGroup));
    }

    private static function archiveRow(): Action
    {
        return ProductResource::archiveAction()->hidden(fn (Product $record): bool => $record->trashed());
    }

    private static function setStatus(): BulkAction
    {
        return BulkAction::make('setStatus')->label('Set status')->icon('heroicon-m-check-circle')
            ->visible(fn (): bool => Gate::allows('Update:Product'))
            ->schema([Select::make('status')->label('Status')->options(ProductResource::STATUSES)->required()])
            ->action(fn (Collection $records, array $data) => self::change($records, fn (Product $product): array => ['status' => (string) $data['status']], 'Status set'))
            ->deselectRecordsAfterCompletion();
    }

    private static function addToGroup(): BulkAction
    {
        return BulkAction::make('addToGroup')->label('Add to group')->icon('heroicon-m-rectangle-stack')
            ->visible(fn (): bool => Gate::allows('Update:Product'))
            ->schema([Select::make('group')->label('Group')->required()->options(fn (): array => ProductResource::groupOptions())])
            ->action(fn (Collection $records, array $data) => self::change($records, fn (Product $product): array => [
                'collection_ids' => array_values(array_unique([...array_map(fn (ProductGroup $group): int => (int) $group->getKey(), self::groupsOf($product)), (int) $data['group']])),
            ], 'Added to the group'))
            ->deselectRecordsAfterCompletion();
    }

    private static function archive(): BulkAction
    {
        return BulkAction::make('archive')->label('Archive')->icon('heroicon-m-archive-box')->color('danger')
            ->visible(fn (): bool => Gate::allows('Delete:Product'))
            ->requiresConfirmation()
            ->modalHeading('Archive the chosen products?')
            ->modalDescription('Contracts stop selling them straight away. Their prices, images and history are kept.')
            ->action(fn (Collection $records) => Outcome::run(function () use ($records): void {
                DB::transaction(function () use ($records): void {
                    foreach ($records as $product) {
                        if ($product instanceof Product) {
                            app(ProductWrites::class)->archive($product);
                        }
                    }
                });
            }, 'Products archived'))
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Saves each chosen product through ProductWrites with the one field changed, in one transaction.
     *
     * @param  Collection<int, Model>  $records
     * @param  \Closure(Product): array<string, mixed>  $changes
     */
    private static function change(Collection $records, \Closure $changes, string $success): void
    {
        Outcome::run(function () use ($records, $changes): void {
            DB::transaction(function () use ($records, $changes): void {
                foreach ($records as $product) {
                    if ($product instanceof Product) {
                        app(ProductWrites::class)->update($product, [
                            'name' => (string) $product->translateAttribute('name'),
                            'description' => (string) $product->translateAttribute('description'),
                            'status' => $product->status,
                            'product_type_id' => $product->product_type_id,
                            'collection_ids' => array_map(fn (ProductGroup $group): int => (int) $group->getKey(), self::groupsOf($product)),
                            ...$changes($product),
                        ]);
                    }
                }
            });
        }, $success);
    }

    /** The first gallery image's address for a list row, or null. */
    public static function thumbnail(Product $product): ?string
    {
        $first = $product->media->where('collection_name', config('lunar.media.collection'))->sortBy([['order_column', 'asc'], ['id', 'asc']])->first();

        return $first instanceof Media ? ProductScreen::imageUrl($first) : null;
    }
}
