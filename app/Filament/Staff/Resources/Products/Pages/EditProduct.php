<?php

namespace App\Filament\Staff\Resources\Products\Pages;

use App\Filament\Outcome;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Filament\Staff\Resources\Products\ProductScreen;
use App\Lunar\Models\Media;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\Cents;
use App\Lunar\Staff\ImageWrites;
use App\Lunar\Staff\OptionWrites;
use App\Lunar\Staff\PriceWrites;
use App\Lunar\Staff\ProductWrites;
use App\Lunar\Staff\StockWrites;
use App\Lunar\Staff\VariantWrites;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Lunar\Models\Collection;
use Lunar\Models\ProductOptionValue;

/**
 * The one-page product editor (Figma 18:2). Every save goes through the audited writers in
 * App\Lunar\Staff (ProductWrites, VariantWrites, StockWrites, ImageWrites), which check the
 * permission again; this page collects input and shows the outcome. Archive is in the Status card.
 */
class EditProduct extends EditRecord
{
    protected static string $resource = ProductResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    /** Which grid view shows: stock, price or sku. */
    public string $variantsTab = 'stock';

    public function showVariantsTab(string $tab): void
    {
        $this->variantsTab = in_array($tab, ['stock', 'price', 'sku'], true) ? $tab : 'stock';
    }

    /** Whether the variants table (add, edit, archive) is open under the grid. */
    public bool $editingVariants = false;

    /**
     * The Figma top bar breadcrumb: "Products › the product's name". The shell view reads this.
     *
     * @return array{label: string, url: string, current: string}|null
     */
    public static function trail(?string $ignored = null): ?array
    {
        $id = request()->route('record');
        $product = is_string($id) && ctype_digit($id) ? Product::query()->find((int) $id) : null;

        return $product === null ? null : ['label' => 'Products', 'url' => ProductResource::getUrl('index'), 'current' => (string) ($product->translateAttribute('name') ?? 'Product '.$product->getKey())];
    }

    /** The variants table stays out of sight until "Edit all variants" opens it. */
    public function getRelationManagersContentComponent(): Component
    {
        return parent::getRelationManagersContentComponent()->visible(fn (): bool => $this->editingVariants);
    }

    private ?ProductScreen $screen = null;

    /** Everything the cards read, loaded once per request; a change drops it so the next draw is fresh. */
    public function screen(): ProductScreen
    {
        $product = $this->getRecord();
        abort_unless($product instanceof Product, 404);

        return $this->screen ??= new ProductScreen($product);
    }

    private function changed(): void
    {
        $this->screen = null;
        $this->getRecord()->refresh();
    }

    /** @return array<string, mixed> */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $product = $this->getRecord();
        abort_unless($product instanceof Product, 404);

        return [
            'name' => (string) $product->translateAttribute('name'),
            'description' => (string) $product->translateAttribute('description'),
            'status' => $product->status,
            'product_type_id' => $product->product_type_id,
            'collection_ids' => $product->collections()->pluck((new Collection)->getQualifiedKeyName())->all(),
            'price' => $this->screen()->lowestPriceCents(),
            'cost' => $this->screen()->costCents(),
        ];
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless($record instanceof Product, 404);

        // The groups are changed by their own chips, so a save keeps whatever the product is in now.
        $data['collection_ids'] = $record->collections()->pluck((new Collection)->getQualifiedKeyName())->map(fn (mixed $id): int => (int) $id)->all();

        return Outcome::saving(function () use ($record, $data): Model {
            // One transaction: a refused price or cost leaves the title, status and type unsaved too.
            $saved = DB::transaction(function () use ($record, $data): Product {
                $saved = app(ProductWrites::class)->update($record, $data);
                $this->savePricing($saved, $data['price'] ?? null, $data['cost'] ?? null);

                return $saved;
            });
            $this->screen = null;

            return $saved;
        }, 'Product not saved');
    }

    /** Price and cost arrive as cents (MoneyInput), or as the typed text when it is not an amount. */
    private function savePricing(Product $product, mixed $price, mixed $cost): void
    {
        $prices = app(PriceWrites::class);
        $current = $this->screen()->lowestPriceCents();
        $currentCost = $this->screen()->costCents();

        if ($price !== null && ! is_int($price)) {
            throw ValidationException::withMessages(['price' => 'Enter the price in dollars, like 42.00.']);
        }
        if ($cost !== null && ! is_int($cost)) {
            throw ValidationException::withMessages(['cost' => 'Enter the cost in dollars, like 18.50.']);
        }

        if ($price !== null && $price !== $current) {
            $prices->setBasePrice($product, $price);
        }
        if ($cost !== $currentCost) {
            $prices->setCost($product, $cost);
        }
    }

    /** Add the product to a group from the "Add to a group…" box. */
    public function addGroup(int|string $collectionId): void
    {
        $product = $this->getRecord();
        abort_unless($product instanceof Product, 404);
        $ids = array_column($this->screen()->groups()['in'], 'id');
        Outcome::run(fn () => app(ProductWrites::class)->setCollections($product, [...$ids, (int) $collectionId]), 'Added to the group');
        $this->changed();
    }

    public function removeGroup(int $collectionId): void
    {
        $product = $this->getRecord();
        abort_unless($product instanceof Product, 404);
        $ids = array_values(array_filter(array_column($this->screen()->groups()['in'], 'id'), fn (int $id): bool => $id !== $collectionId));
        Outcome::run(fn () => app(ProductWrites::class)->setCollections($product, $ids), 'Removed from the group');
        $this->changed();
    }

    /** One variant's reference price, from the Price view of the grid. */
    public function setVariantPrice(int $variantId, string $dollars): void
    {
        $variant = $this->ownVariant($variantId);
        Outcome::run(function () use ($variant, $dollars): void {
            try {
                $cents = Cents::fromDollars($dollars);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['price' => 'Enter the price in dollars, like 42.00.']);
            }
            app(PriceWrites::class)->setVariantPrice($variant, $cents);
        }, 'Price saved');
        $this->changed();
    }

    /** Colours of one option's values, from the option's Edit box. */
    public function editOptionAction(): Action
    {
        return Action::make('editOption')->label('Edit')->modalHeading('Edit option')->modalWidth('md')
            ->visible(fn (): bool => Gate::allows('Manage:ProductOptionValues'))
            ->fillForm(fn (array $arguments): array => $this->swatchValues((int) ($arguments['option'] ?? 0)))
            ->schema(fn (array $arguments): array => collect($this->optionRow((int) ($arguments['option'] ?? 0))['valueIds'] ?? [])->map(
                fn (int $valueId, int $index): TextInput => TextInput::make('swatch_'.$valueId)
                    ->label(($this->optionRow((int) ($arguments['option'] ?? 0))['values'][$index] ?? 'Value').' swatch colour')
                    ->placeholder('#1F2A5C')->maxLength(7)->helperText('A colour as #RRGGBB. Leave empty for none.')
            )->all())
            ->action(function (array $data, array $arguments): void {
                $row = $this->optionRow((int) ($arguments['option'] ?? 0));
                Outcome::run(function () use ($row, $data): void {
                    foreach ($row['valueIds'] ?? [] as $index => $valueId) {
                        $hex = $data['swatch_'.$valueId] ?? null;
                        if (($hex === null || $hex === '' ? null : mb_strtoupper(trim((string) $hex))) !== ($row['swatches'][$index] === null ? null : mb_strtoupper($row['swatches'][$index]))) {
                            app(OptionWrites::class)->setSwatch($valueId, is_string($hex) ? $hex : null);
                        }
                    }
                }, 'Option saved');
                $this->changed();
            });
    }

    /** @return array{id: int, name: string, values: list<string>, valueIds: list<int>, swatches: list<?string>}|array{} */
    private function optionRow(int $optionId): array
    {
        return collect($this->screen()->options())->firstWhere('id', $optionId) ?? [];
    }

    /** @return array<string, ?string> */
    private function swatchValues(int $optionId): array
    {
        $row = $this->optionRow($optionId);

        return collect($row['valueIds'] ?? [])->mapWithKeys(fn (int $valueId, int $index): array => ['swatch_'.$valueId => $row['swatches'][$index]])->all();
    }

    public function getHeading(): string|Htmlable
    {
        $screen = $this->screen();
        $product = $this->getRecord();
        abort_unless($product instanceof Product, 404);

        return new HtmlString(view('filament.staff.products.heading', [
            'title' => (string) ($product->translateAttribute('name') ?? 'Product '.$product->getKey()),
            'status' => $product->status,
            'backUrl' => ProductResource::getUrl('index'),
            'facts' => collect([
                $screen->variantCount().' '.($screen->variantCount() === 1 ? 'variant' : 'variants'),
                Gate::allows('ViewAny:ContractCatalogue') ? 'in '.$screen->contractCount().' '.($screen->contractCount() === 1 ? 'contract' : 'contracts') : null,
                ($edited = $screen->lastEdited()) === null ? null : 'last edited by '.$edited,
            ])->filter()->implode(' · '),
        ])->render());
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('duplicate')->label('Duplicate')->icon('heroicon-o-document-duplicate')->color('gray')
                ->visible(fn (): bool => Gate::allows('Create:Product'))
                ->action(function (): void {
                    $product = $this->getRecord();
                    abort_unless($product instanceof Product, 404);
                    $copy = null;
                    Outcome::run(function () use ($product, &$copy): void {
                        $copy = app(ProductWrites::class)->create([
                            'name' => mb_substr('Copy of '.(string) $product->translateAttribute('name'), 0, 255),
                            'description' => (string) $product->translateAttribute('description'),
                            'status' => 'draft',
                            'product_type_id' => $product->product_type_id,
                            'collection_ids' => $product->collections()->pluck((new Collection)->getQualifiedKeyName())->all(),
                        ]);
                    }, 'Draft copy created');

                    if ($copy instanceof Product) {
                        $this->redirect(ProductResource::getUrl('edit', ['record' => $copy]));
                    }
                }),
            $this->getSaveFormAction()->formId('form')->label('Save')->keyBindings(['mod+s']),
            Action::make('addImages')->label('Add images')->modalWidth('lg')
                ->visible(fn (): bool => Gate::allows('create', Media::class))
                ->extraAttributes(['class' => 'hidden'])
                ->schema([
                    FileUpload::make('files')->label('Images')->required()->multiple()->storeFiles(false)
                        ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp'])->maxSize(ImageWrites::MAX_KILOBYTES),
                ])
                ->action(function (array $data): void {
                    $product = $this->getRecord();
                    abort_unless($product instanceof Product, 404);
                    Outcome::run(function () use ($product, $data): void {
                        foreach ((array) $data['files'] as $file) {
                            app(ImageWrites::class)->upload($product, $file);
                        }
                    }, 'Images uploaded');
                    $this->changed();
                }),
        ];
    }

    protected function getFormActions(): array
    {
        return [];
    }

    /** @param  list<int|string>  $orderedIds */
    public function reorderImages(array $orderedIds): void
    {
        $product = $this->getRecord();
        abort_unless($product instanceof Product, 404);
        Outcome::run(fn () => app(ImageWrites::class)->reorder($product, $orderedIds), 'Image order saved');
        $this->changed();
    }

    public function deleteImage(int $mediaId): void
    {
        $product = $this->getRecord();
        abort_unless($product instanceof Product, 404);
        Outcome::run(fn () => app(ImageWrites::class)->delete($product, $mediaId), 'Image deleted');
        $this->changed();
    }

    public function setStock(int $variantId, int|string $quantity): void
    {
        $variant = $this->ownVariant($variantId);
        Outcome::run(fn () => app(StockWrites::class)->set($variant, $quantity, 'Changed on the product screen'), 'Stock count saved');
        $this->changed();
    }

    public function setSku(int $variantId, string $sku): void
    {
        $variant = $this->ownVariant($variantId);
        Outcome::run(fn () => app(VariantWrites::class)->update($variant, [
            'sku' => trim($sku),
            'option_value_ids' => $variant->values()->pluck((new ProductOptionValue)->getQualifiedKeyName())->map(fn (mixed $id): int => (int) $id)->all(),
        ]), 'SKU saved');
        $this->changed();
    }

    /** A variant of this product only: another product's variant id is a 404. */
    private function ownVariant(int $variantId): ProductVariant
    {
        $product = $this->getRecord();
        abort_unless($product instanceof Product, 404);

        $variant = $product->variants()->whereKey($variantId)->firstOrFail();
        abort_unless($variant instanceof ProductVariant, 404);

        return $variant;
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Product saved';
    }
}
