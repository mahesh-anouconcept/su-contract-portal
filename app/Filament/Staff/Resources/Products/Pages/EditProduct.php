<?php

namespace App\Filament\Staff\Resources\Products\Pages;

use App\Filament\Outcome;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Filament\Staff\Resources\Products\ProductScreen;
use App\Lunar\Models\Media;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\ImageWrites;
use App\Lunar\Staff\ProductWrites;
use App\Lunar\Staff\StockWrites;
use App\Lunar\Staff\VariantWrites;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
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
        ];
    }

    /** @param  array<string, mixed>  $data */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        abort_unless($record instanceof Product, 404);

        return Outcome::saving(fn (): Model => app(ProductWrites::class)->update($record, $data), 'Product not saved');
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
