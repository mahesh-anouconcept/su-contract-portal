<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Audit\ActivityLog;
use App\ContractEngine\ContractVersions;
use App\Filament\Outcome;
use App\Lunar\Models\Price;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\Cents;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ContractPriceGridInput;
use App\Models\Audit;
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

    /** The product rows opened to show their variants. @var list<int> */
    public array $expandedProducts = [];

    /** Is the price history panel open? */
    public bool $showPriceHistory = false;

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

    /** Changes when typed prices are thrown away, so the inputs are drawn again with the saved price. */
    public int $priceEpoch = 0;

    public function discardPriceChanges(): void
    {
        $this->priceEpoch++;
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

    /** One price typed on a product row: it becomes a pending change for every variant of the product the contract sells. */
    public function stageProductRowPrice(int $productId, string $value): void
    {
        abort_unless(self::permits('Update:ContractPrice'), 403);
        $this->enterContract();
        $variantIds = array_keys(array_filter(app(ContractCatalogueWrites::class)->overview($this->openContract())['variants'], fn (int $product): bool => $product === $productId));
        abort_if($variantIds === [], 404);

        foreach ($variantIds as $variantId) {
            $this->stageProductPrice($variantId, $value);
        }
    }

    public function toggleProductRow(int $productId): void
    {
        $this->expandedProducts = in_array($productId, $this->expandedProducts, true) ? array_values(array_diff($this->expandedProducts, [$productId])) : [...$this->expandedProducts, $productId];
    }

    public function togglePriceHistory(): void
    {
        abort_unless(self::permits('ViewAny:ContractCatalogue'), 403);
        $this->showPriceHistory = ! $this->showPriceHistory;
    }

    /** Stops selling a product: every variant of it, each removed through the audited service. */
    public function removeProductFromContract(int $productId): void
    {
        abort_unless(self::permits('Update:ContractProduct'), 403);
        $this->enterContract();
        $contract = $this->openContract();
        $variantIds = array_keys(array_filter(app(ContractCatalogueWrites::class)->overview($contract)['variants'], fn (int $product): bool => $product === $productId));
        abort_if($variantIds === [], 404);

        Outcome::run(function () use ($contract, $variantIds): void {
            foreach (ProductVariant::query()->whereKey($variantIds)->get() as $variant) {
                app(ContractCatalogueWrites::class)->changeVariant($contract, $variant, false);
            }
        }, 'No longer sold in this contract');

        foreach ($variantIds as $variantId) {
            unset($this->priceInputs[$variantId], $this->priceErrors[$variantId]);
        }
    }

    /**
     * This contract's price changes, newest first, from the audit entries of its prices (the audit scope keeps them to the
     * open contract).
     *
     * @return list<array{when: string, what: string, before: string, after: string, reason: string, who: string}>
     */
    protected function priceHistory(): array
    {
        if (! self::permits('ViewAny:ContractCatalogue')) {
            return [];
        }

        $audits = Audit::query()->where('auditable_type', (new Price)->getMorphClass())->whereIn('event', ['created', 'updated'])->latest('id')->limit(50)->get();
        $prices = Price::query()->whereIn('id', $audits->pluck('auditable_id'))->get()->keyBy('id');
        $variants = ProductVariant::query()->whereIn('id', $prices->pluck('priceable_id'))->with('product')->get()->keyBy('id');
        $money = fn (mixed $values): string => is_array($values) && isset($values['price']) && is_numeric($values['price']) ? Cents::format((int) $values['price']) : '—';

        return $audits->map(function (Audit $audit) use ($prices, $variants, $money): array {
            $variant = $variants->get($prices->get($audit->auditable_id)?->priceable_id);

            return [
                'when' => $audit->created_at?->timezone('Australia/Sydney')->format('d/m/Y H:i') ?? '',
                'what' => $variant === null ? 'A removed variant' : (string) ($variant->product?->translateAttribute('name') ?? 'Product').' · '.($variant->getOption() ?: $variant->sku),
                'before' => $money($audit->old_values),
                'after' => $money($audit->new_values),
                'reason' => str_starts_with((string) $audit->tags, 'reason: ') ? substr((string) $audit->tags, 8) : '',
                'who' => ActivityLog::actorName($audit),
            ];
        })->all();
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

        $rows = $variants->groupBy('product_id')->take(25)->map(function ($group, $productId) use ($overview): array {
            $items = $group->values()->map(fn (ProductVariant $variant): array => [
                'id' => $variant->id,
                'option' => $variant->getOption() ?: (string) $variant->sku,
                'base' => $variant->basePriceCents(),
                'price' => $overview['prices'][$variant->id] ?? null,
                'typed' => $this->priceInputs[$variant->id] ?? null,
                'error' => $this->priceErrors[$variant->id] ?? null,
            ]);
            $prices = $items->pluck('price')->unique();
            $bases = $items->pluck('base')->filter(fn (?int $cents): bool => $cents !== null)->unique();
            $typed = $items->pluck('typed')->unique();
            $first = (string) $items->first()['option'];
            $last = (string) $items->last()['option'];

            return [
                'id' => (int) $productId,
                'product' => (string) ($group->first()->product?->translateAttribute('name') ?? 'Product '.$productId),
                'sizes' => $items->count() === 1 || $first === $last ? $first : $first.'–'.$last,
                'base' => match (true) {
                    $bases->isEmpty() => null,
                    $bases->count() === 1 => Cents::format((int) $bases->first()),
                    default => Cents::format((int) $bases->min()).'–'.Cents::format((int) $bases->max()),
                },
                'price' => $prices->count() === 1 && $prices->first() !== null ? Cents::decimal((int) $prices->first()) : null,
                'varies' => $prices->count() > 1,
                'typed' => $typed->count() === 1 ? $typed->first() : null,
                'pending' => $typed->filter()->isNotEmpty(),
                'error' => $items->pluck('error')->filter()->first(),
                'variants' => $items->map(fn (array $item): array => [...$item, 'price' => $item['price'] === null ? null : Cents::decimal($item['price']), 'base' => $item['base'] === null ? null : Cents::format($item['base'])])->all(),
            ];
        })->values()->all();

        $changes = [];
        foreach ($rows as $row) {
            $typed = array_values(array_filter(array_column($row['variants'], 'typed'), fn (mixed $value): bool => $value !== null));

            if ($typed !== [] && $row['error'] === null) {
                $changes[] = ['label' => $row['product'].(count($row['variants']) > 1 ? ' · '.count($typed).' '.(count($typed) === 1 ? 'variant' : 'variants') : ''), 'before' => $row['varies'] ? 'varies' : $row['price'], 'after' => $typed[0]];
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
            'total' => $variants->pluck('product_id')->unique()->count(),
            'expanded' => $this->expandedProducts,
            'showHistory' => $this->showPriceHistory,
            'history' => $this->showPriceHistory ? $this->priceHistory() : [],
            'productCount' => count($overview['products']),
            'canPrice' => self::permits('Update:ContractPrice'),
            'canAdd' => self::permits('Update:ContractProduct'),
            'changes' => $changes,
            'found' => $found,
            'unpublished' => app(ContractVersions::class)->live() === null,
        ];
    }
}
