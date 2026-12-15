<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\ContractEngine\ContractVersions;
use App\Filament\Outcome;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\Cents;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ContractPriceGridInput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The products and contract prices card, shared by the contract editor and the contract's Catalogue tab. Live data:
 * every change goes through ContractCatalogueWrites (permission, contract and audit are checked there again). Prices
 * are typed in the grid, collected as pending changes, and applied together with one reason. The host page uses
 * ManagesContractAccounts for `enterContract()`, `openContract()` and `permits()`.
 */
trait ManagesContractProducts
{
    /** What the search box filters the sold variants by. */
    public string $productFilter = '';

    /** What the "Add products" row searches the catalogue for. */
    public string $productSearch = '';

    /** Typed prices not applied yet: variant id => dollars as typed. */
    public array $priceInputs = [];

    /** The reason for the pending price changes. */
    public string $priceReason = '';

    /** @var array<int, string> variant id => the reason a typed price was refused */
    public array $priceErrors = [];

    /** A price typed in the grid becomes a pending change; the same as the current price clears it. */
    public function stageProductPrice(int $variantId, string $value): void
    {
        abort_unless(self::permits('Update:ContractPrice'), 403);
        $this->enterContract();
        $overview = app(ContractCatalogueWrites::class)->overview($this->openContract());
        abort_unless(isset($overview['variants'][$variantId]), 404);
        unset($this->priceErrors[$variantId]);

        if (trim($value) === '') {
            unset($this->priceInputs[$variantId]);

            return;
        }

        try {
            $cents = ContractPriceGridInput::price($value);
        } catch (ValidationException $invalid) {
            $this->priceInputs[$variantId] = $value;
            $this->priceErrors[$variantId] = $invalid->getMessage();

            return;
        }

        if ($cents === ($overview['prices'][$variantId] ?? null)) {
            unset($this->priceInputs[$variantId]);

            return;
        }

        $this->priceInputs[$variantId] = $value;
    }

    public function discardPriceChanges(): void
    {
        $this->priceInputs = [];
        $this->priceErrors = [];
        $this->priceReason = '';
    }

    /** Applies every pending price at once, with the reason, as one audited change. */
    public function applyPriceChanges(): void
    {
        abort_unless(self::permits('Update:ContractPrice'), 403);
        $this->enterContract();
        $contract = $this->openContract();
        $this->validate(['priceReason' => ['required', 'string', 'min:3', 'max:200']], [], ['priceReason' => 'reason']);

        $overview = app(ContractCatalogueWrites::class)->overview($contract);
        $rows = [];

        foreach ($this->priceInputs as $variantId => $typed) {
            if (isset($this->priceErrors[$variantId]) || ! isset($overview['variants'][$variantId])) {
                $this->addError('priceReason', 'Correct the highlighted prices first.');

                return;
            }

            $before = $overview['prices'][$variantId] ?? null;
            $rows[$variantId] = ['wasSold' => true, 'before' => $before, 'sell' => true, 'price' => ContractPriceGridInput::price($typed)];
        }

        if ($rows === []) {
            return;
        }

        if (Outcome::run(fn () => app(ContractCatalogueWrites::class)->saveGrid($contract, $rows, $this->priceReason), count($rows) === 1 ? 'Price change applied' : count($rows).' price changes applied')) {
            $this->discardPriceChanges();
        }
    }

    /** Adds every catalogue variant of a product to the contract, at the base price. */
    public function addProductToContract(int $productId): void
    {
        abort_unless(self::permits('Update:ContractProduct'), 403);
        $this->enterContract();
        $contract = $this->openContract();
        $variants = ProductVariant::query()->where('product_id', $productId)->whereHas('product')->get();
        abort_if($variants->isEmpty(), 404);
        $overview = app(ContractCatalogueWrites::class)->overview($contract);
        $rows = [];

        foreach ($variants->reject(fn (ProductVariant $variant): bool => isset($overview['variants'][$variant->id])) as $variant) {
            $rows[$variant->id] = ['wasSold' => false, 'before' => null, 'sell' => true, 'price' => null];
        }

        if ($rows !== [] && Outcome::run(fn () => app(ContractCatalogueWrites::class)->saveGrid($contract, $rows, 'Added to the contract'), 'Product added')) {
            $this->productSearch = '';
        }
    }

    /** Stops selling one variant: its price is removed with it. */
    public function removeProductVariant(int $variantId): void
    {
        abort_unless(self::permits('Update:ContractProduct'), 403);
        $this->enterContract();
        $variant = ProductVariant::query()->whereKey($variantId)->first() ?? abort(404);
        $contract = $this->openContract();
        abort_unless(isset(app(ContractCatalogueWrites::class)->overview($contract)['variants'][$variantId]), 404);

        Outcome::run(fn () => app(ContractCatalogueWrites::class)->changeVariant($contract, $variant, false), 'No longer sold in this contract');
        unset($this->priceInputs[$variantId], $this->priceErrors[$variantId]);
    }

    /** @return array<string, mixed> */
    protected function productsView(): array
    {
        $canSee = self::permits('ViewAny:ContractCatalogue');
        $overview = $canSee ? app(ContractCatalogueWrites::class)->overview($this->openContract()) : ['products' => [], 'variants' => [], 'prices' => []];
        $filter = trim($this->productFilter);
        $variants = $overview['variants'] === [] ? collect() : ProductVariant::query()->whereHas('product')->whereKey(array_keys($overview['variants']))->with('product')
            ->when($filter !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->whereLike('sku', '%'.addcslashes($filter, '%_\\').'%')
                ->orWhereHas('product', fn (Builder $product) => $product->whereLike('attribute_data->name->value->'.app()->getLocale(), '%'.addcslashes($filter, '%_\\').'%'))))
            ->orderBy('product_id')->orderBy('id')->get();

        $rows = $variants->take(25)->map(fn (ProductVariant $variant): array => [
            'id' => $variant->id,
            'product' => (string) ($variant->product?->translateAttribute('name') ?? 'Product '.$variant->product_id),
            'option' => $variant->getOption() ?: (string) $variant->sku,
            'base' => $variant->basePriceCents() === null ? null : Cents::format($variant->basePriceCents()),
            'price' => isset($overview['prices'][$variant->id]) ? Cents::decimal($overview['prices'][$variant->id]) : null,
            'typed' => $this->priceInputs[$variant->id] ?? null,
            'error' => $this->priceErrors[$variant->id] ?? null,
        ])->all();

        $changes = [];
        foreach ($this->priceInputs as $variantId => $typed) {
            $row = collect($rows)->firstWhere('id', $variantId);

            if ($row !== null && ! isset($this->priceErrors[$variantId])) {
                $changes[] = ['label' => $row['product'].' · '.$row['option'], 'before' => $row['price'], 'after' => $typed];
            }
        }

        $search = trim($this->productSearch);
        $found = $search === '' || ! self::permits('Update:ContractProduct') ? [] : Product::query()->whereNotIn('id', $overview['products'])
            ->where(fn (Builder $query) => $query
                ->whereLike('attribute_data->name->value->'.app()->getLocale(), '%'.addcslashes($search, '%_\\').'%')
                ->orWhereHas('variants', fn (Builder $variants) => $variants->whereLike('sku', '%'.addcslashes($search, '%_\\').'%')))
            ->orderBy('id')->limit(8)->get()->mapWithKeys(fn (Product $product): array => [$product->id => (string) ($product->translateAttribute('name') ?? 'Product '.$product->id)])->all();

        return [
            'canSee' => $canSee,
            'search' => $search,
            'rows' => $rows,
            'total' => $variants->count(),
            'productCount' => count($overview['products']),
            'canPrice' => self::permits('Update:ContractPrice'),
            'canAdd' => self::permits('Update:ContractProduct'),
            'changes' => $changes,
            'found' => $found,
            'unpublished' => app(ContractVersions::class)->live() === null,
        ];
    }
}
