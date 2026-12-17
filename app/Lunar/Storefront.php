<?php

namespace App\Lunar;

use App\Allowances\Allowances;
use App\Auth\ClientAccess;
use App\ContractEngine\ContractVersions;
use App\Enums\Payer;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\OrderLine;
use App\Lunar\Models\Price;
use App\Lunar\Models\Product as ProductModel;
use App\Lunar\Models\ProductVariant;
use App\Models\AllowanceAccount;
use App\Models\Membership;
use App\Orders\OrderRefused;
use App\Orders\OrderRules;
use App\Orders\OrderSummary;
use App\Orders\PayerSplit;
use App\Orders\PricedItem;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator as Page;
use Lunar\Models\Collection;
use Lunar\Models\Currency;
use Lunar\Models\Product;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;

/**
 * What the shop screens read: the contract's products, their pictures, sizes, prices and stock,
 * and what the signed-in person's allowance covers. Everything comes through Catalogue, so only
 * this contract's published products and selected variants are ever found; another contract's
 * product reads as not found. Prices are the contract's own, in cents with GST, and the cover
 * message is worked out by PayerSplit, the same code that decides the order. Every value is plain
 * text, shown escaped.
 *
 * @phpstan-type Card array{id: int, name: string, from_cents: int|null, image: int|null, variant: int|null, colours: list<string>, low_stock: bool}
 * @phpstan-type Variant array{id: int, sku: string, option: string, cents: int, stock: string, can_add: bool, left: int, colour: string|null, size: string|null}
 * @phpstan-type Cover array{ok: bool, message: string, covered: int, paid: int, pay_cents: int}
 */
final class Storefront
{
    public const PER_PAGE = 12;

    public function __construct(
        private readonly Catalogue $catalogue,
        private readonly ClientAccess $access,
        private readonly ContractVersions $versions,
        private readonly PayerSplit $split,
    ) {}

    /** True once the contract has a live version: before that nobody can order. */
    public function isOpen(): bool
    {
        return $this->versions->live() !== null;
    }

    /**
     * The collections that hold at least one of this contract's products.
     *
     * @return list<array{id: int, name: string, count: int}>
     */
    public function categories(): array
    {
        $ids = $this->catalogue->browse()->select('id')->toBase();

        $categories = [];

        foreach (Collection::query()->withCount(['products as shown_count' => fn ($products) => $products->whereIn('lunar_products.id', $ids)])->whereHas('products', fn ($products) => $products->whereIn('lunar_products.id', $ids))->orderBy('id')->get() as $collection) {
            if (! $collection instanceof Collection) {
                continue;
            }

            $categories[] = ['id' => (int) $collection->getKey(), 'name' => (string) ($collection->translateAttribute('name') ?? 'Category'), 'count' => (int) $collection->getAttribute('shown_count')];
        }

        return $categories;
    }

    /** How many products this contract's shop has in all, before any search or category. */
    public function productCount(): int
    {
        return $this->catalogue->browse('')->count();
    }

    /**
     * One page of products: most ordered first by default (units on this contract's orders), or by age.
     *
     * @return LengthAwarePaginator<int, Card>
     */
    public function page(string $search, ?int $category, int $page, string $sort = 'popular'): LengthAwarePaginator
    {
        $query = $this->catalogue->browse($search)->when($category !== null, fn ($products) => $products->whereHas('collections', fn ($collections) => $collections->whereKey($category)));
        $total = (clone $query)->count();
        $pageIds = $this->orderedIds($query, $sort, max(1, $page));
        $products = $this->catalogue->browse($search)->whereIn('id', $pageIds)->get()->sortBy(fn ($product): int => (int) array_search($product->getKey(), $pageIds, true))->values();
        $variants = $this->catalogue->selectedVariantsQuery()->with(['taxClass', 'values.option'])->whereIn('product_id', $products->modelKeys())->get()->groupBy('product_id');
        $prices = $this->pricesFor($variants->flatten()->all());
        $cards = [];

        foreach ($products as $product) {
            $own = $variants->get($product->getKey(), collect());
            $cents = array_filter(array_map(fn (ProductVariant $variant): ?int => $prices[$variant->getKey()] ?? null, $own->all()));
            $cheapest = $cents === [] ? null : array_search(min($cents), array_map(fn (ProductVariant $variant): ?int => $prices[$variant->getKey()] ?? null, $own->all()), true);
            $sold = $own->filter(fn (ProductVariant $variant): bool => isset($prices[$variant->getKey()]));
            $stock = $sold->sum(fn (ProductVariant $variant): int => max(0, (int) $variant->stock));
            $counted = $sold->isNotEmpty() && $sold->every(fn (ProductVariant $variant): bool => $variant->tracksStock());
            $cards[] = [
                'id' => (int) $product->getKey(),
                'name' => (string) ($product->translateAttribute('name') ?? 'Item'),
                'from_cents' => $cents === [] ? null : min($cents),
                'image' => $this->catalogue->mediaOf($product->getKey())[0]['id'] ?? null,
                'variant' => $cheapest === null || $cheapest === false ? null : (int) $own->all()[$cheapest]->getKey(),
                'colours' => array_values($own->map(fn (ProductVariant $variant): ?string => $this->optionValue($variant, 'colou?r'))->filter()->unique()->all()),
                'low_stock' => $counted && $stock > 0 && $stock <= 5,
            ];
        }

        return new Page($cards, $total, self::PER_PAGE, max(1, $page), ['path' => request()->url(), 'pageName' => 'page']);
    }

    /**
     * The ids on one page, in the order asked for. "Most ordered" counts product units on this
     * contract's own order lines (the lines are contract-scoped); ties and "oldest" go by id.
     *
     * @param  Builder<Product>  $query
     * @return list<int>
     */
    private function orderedIds($query, string $sort, int $page): array
    {
        $ids = $query->orderBy('id', $sort === 'newest' ? 'desc' : 'asc')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if ($sort === 'popular') {
            $units = ProductModel::query()->whereIn('id', $ids)
                ->withSum(['orderLines as units' => fn ($lines) => $lines->where('line_type', 'product')], 'quantity')
                ->pluck('units', 'id')->map(fn ($sum): int => (int) $sum)->all();

            usort($ids, fn (int $a, int $b): int => [$units[$b] ?? 0, $a] <=> [$units[$a] ?? 0, $b]);
        }

        return array_slice($ids, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
    }

    /**
     * What this contract says about a product that the buying screen shows: the return window and
     * reasons, and any embroidery or print on it with its extra lead time. Read from the live version.
     *
     * @return array{return_days: int|null, reasons: list<string>, decoration: array{method: string, lead_days: int, no_change: bool}|null}
     */
    public function policy(int $productId): array
    {
        $version = $this->versions->live();
        $blocks = [];

        foreach ($version?->snapshot['parts'] ?? [] as $part) {
            foreach ($part as $block) {
                $blocks[$block['type']] = $block['data'];
            }
        }

        $returns = $blocks['returns'] ?? null;
        $decoration = $blocks['decoration'] ?? [];
        $methods = [];
        $applied = null;

        foreach ($decoration['decorations'] ?? [] as $row) {
            $methods[mb_strtolower((string) ($row['name'] ?? ''))] = (string) ($row['method'] ?? '');
        }

        foreach ($decoration['applies'] ?? [] as $row) {
            if ((int) ($row['product_id'] ?? 0) === $productId) {
                $applied = $row;
                break;
            }
        }

        $method = $applied === null ? null : ($methods[mb_strtolower((string) ($applied['decoration'] ?? ''))] ?? null);

        return [
            'return_days' => is_array($returns) && isset($returns['return_days']) ? (int) $returns['return_days'] : null,
            'reasons' => is_array($returns) ? array_values(array_map('strval', $returns['reasons'] ?? [])) : [],
            'decoration' => $method === null ? null : [
                'method' => $method === 'print' ? 'Printed' : 'Embroidered',
                'lead_days' => (int) ($blocks['decoration']['lead_time_days'] ?? 0),
                'no_change' => (bool) ($blocks['decoration']['no_change_of_mind_returns'] ?? false),
            ],
        ];
    }

    /**
     * The size and date of the signed-in person's most recent order of this product, to help them pick.
     *
     * @return array{variant: int, label: string, date: string}|null
     */
    public function lastOrdered(int $productId): ?array
    {
        $me = $this->access->current();

        if ($me === null) {
            return null;
        }

        $line = OrderLine::query()->where('membership_id', $me->getKey())->where('product_id', $productId)->where('line_type', 'product')->orderByDesc('id')->first();
        $variant = $line === null ? null : $this->catalogue->selectedVariantsQuery()->with('values.option')->find($line->purchasable_id);

        if ($line === null || $variant === null) {
            return null;
        }

        $label = $this->optionValue($variant, 'size') ?? $variant->getOption();

        return $label === '' ? null : ['variant' => (int) $variant->getKey(), 'label' => $label, 'date' => $line->created_at?->timezone('Australia/Sydney')->format('d/m/Y') ?? ''];
    }

    /**
     * One product of this contract, with its sizes and pictures.
     *
     * @return array{id: int, name: string, description: string, images: list<int>, variants: list<Variant>, category: array{id: int, name: string}|null}
     *
     * @throws ModelNotFoundException
     */
    public function product(int $id): array
    {
        $this->catalogue->product($id);
        $product = $this->catalogue->browse()->findOrFail($id);
        $variants = $this->catalogue->selectedVariantsQuery()->with(['taxClass', 'values.option'])->where('product_id', $id)->orderBy('id')->get();
        $prices = $this->pricesFor($variants->all());
        $rows = [];

        foreach ($variants as $variant) {
            if (! isset($prices[$variant->getKey()])) {
                continue;
            }

            [$stock, $canAdd] = $this->stock($variant);
            $rows[] = ['id' => $variant->getKey(), 'sku' => (string) $variant->sku, 'option' => $variant->getOption(), 'cents' => $prices[$variant->getKey()], 'stock' => $stock, 'can_add' => $canAdd, 'left' => $variant->tracksStock() ? max(0, (int) $variant->stock) : 0, 'colour' => $this->optionValue($variant, 'colou?r'), 'size' => $this->optionValue($variant, 'size')];
        }

        return [
            'id' => $product->getKey(),
            'name' => (string) ($product->translateAttribute('name') ?? 'Item'),
            'description' => $this->plain($product),
            'images' => array_column($this->catalogue->mediaOf($id), 'id'),
            'variants' => $rows,
            'category' => ($collection = Collection::query()->whereHas('products', fn ($query) => $query->whereKey($product->getKey()))->orderBy('id')->first()) instanceof Collection ? ['id' => (int) $collection->getKey(), 'name' => (string) ($collection->translateAttribute('name') ?? 'Category')] : null,
        ];
    }

    /**
     * What the signed-in person pays for $quantity of this variant, split the way checkout will
     * split it: units their allowance covers, and the rest.
     *
     * @return Cover
     */
    public function cover(int $variantId, int $quantity): array
    {
        $variant = $this->catalogue->selectedVariantsQuery()->with('taxClass')->findOrFail($variantId);
        $unit = $this->pricesFor([$variant])[$variant->getKey()] ?? null;
        $member = $this->access->current();
        $version = $this->versions->live();

        if ($unit === null || $member === null || $version === null) {
            return ['ok' => false, 'message' => $version === null ? 'Your contract hasn’t started yet.' : 'This item has no price for your contract.', 'covered' => 0, 'paid' => 0, 'pay_cents' => 0];
        }

        $net = $this->unitGst($variant);
        $quantity = max(1, min(PayerSplit::MAX_QUANTITY, $quantity));

        try {
            $plan = $this->split->plan($member, [new PricedItem((int) $variant->product_id, 'Item', $quantity, $unit, $net, (int) $variant->getKey())], $version);
        } catch (OrderRefused $refused) {
            return ['ok' => false, 'message' => $refused->getMessage(), 'covered' => 0, 'paid' => 0, 'pay_cents' => 0];
        }

        $covered = 0;
        $employer = 0;
        $paid = 0;
        $pay = 0;

        foreach ($plan as $line) {
            if ($line->payer === Payer::Employee) {
                $paid += $line->quantity;
                $pay += $line->lineTotalCents();
            } elseif ($line->allowanceGroupId !== null) {
                $covered += $line->quantity;
            } else {
                $employer += $line->quantity; // the employer pays everything on this contract, outside any allowance
            }
        }

        $message = match (true) {
            $paid === 0 && $covered > 0 && $employer > 0 => "{$covered} covered by your allowance. The other {$employer} paid by your employer.",
            $paid === 0 && $covered > 0 => 'Covered by your allowance.',
            $covered > 0 => "{$covered} covered by your allowance. You pay ".OrderSummary::dollars($pay).' for the other '.$paid.'.',
            $pay > 0 => 'You pay '.OrderSummary::dollars($pay).'.',
            default => 'Paid by your employer.',
        };

        return ['ok' => true, 'message' => $message, 'covered' => $covered, 'paid' => $paid, 'pay_cents' => $pay];
    }

    /**
     * The signed-in person's allowance units left, per group, for the shop home.
     *
     * @return list<array{group: string, left: string, until: string}>
     */
    public function allowanceSummary(?Membership $person): array
    {
        $version = $this->versions->live();

        // Where the person pays for everything, the allowance is not used, so there is nothing to show.
        if ($person === null || $version === null || OrderRules::whoPays($version)['person_pays_all']) {
            return [];
        }

        $accounts = AllowanceAccount::query()->with('group')->where('membership_id', $person->getKey())->orderBy('allowance_group_id')->get();
        $balances = app(Allowances::class)->balances($accounts->modelKeys());

        return $accounts->map(fn (AllowanceAccount $account): array => [
            'group' => $account->group->name,
            'left' => $account->group->show($balances[$account->getKey()]->available),
            'until' => $account->neverResets() ? 'No reset' : $account->period_end->format('j F Y'),
        ])->all();
    }

    /**
     * The contract price with GST for each variant that has one, in cents.
     *
     * @param  list<ProductVariant>  $variants
     * @return array<int, int> variant id => cents
     */
    private function pricesFor(array $variants): array
    {
        $byId = collect($variants)->keyBy(fn (ProductVariant $variant): int => $variant->getKey());

        if ($byId->isEmpty()) {
            return [];
        }

        $currency = Currency::query()->where('code', 'AUD')->where('decimal_places', 2)->value('id');
        $rows = Price::query()
            ->whereIn('customer_group_id', CustomerGroup::query()->select('id')->toBase())
            ->where('priceable_type', (new ProductVariant)->getMorphClass())
            ->whereIn('priceable_id', $byId->keys())
            ->where('currency_id', $currency)->where('min_quantity', 1)->get();
        $prices = [];

        foreach ($rows as $row) {
            $variant = $byId->get($row->priceable_id);

            if ($variant instanceof ProductVariant && $variant->getUnitQuantity() === 1) {
                $row->setRelation('priceable', $variant);
                $prices[$variant->getKey()] = (int) $row->priceIncTax()->value;
            }
        }

        return $prices;
    }

    private function unitGst(ProductVariant $variant): int
    {
        $price = $this->catalogue->price($variant->getKey());

        if ($price === null) {
            return 0;
        }

        $price->setRelation('priceable', $variant);

        return (int) $price->priceIncTax()->value - (int) $price->getRawOriginal('price');
    }

    /** @return array{string, bool} the stock label and whether it can be added to the cart */
    private function stock(ProductVariant $variant): array
    {
        if ($variant->isWithdrawn()) {
            return ['Unavailable', false];
        }

        // The warehouse holds this stock: no count, no badge, and no refusal for it.
        if (! $variant->tracksStock()) {
            return ['', true];
        }

        if ($variant->canBeFulfilledAtQuantity(1)) {
            return ['In stock', true];
        }

        return $variant->purchasable === 'backorder' ? ['On back order', true] : ['Out of stock', false];
    }

    /** The name of this variant's value for the option whose name matches $pattern (colour, size), or null. */
    private function optionValue(ProductVariant $variant, string $pattern): ?string
    {
        foreach ($variant->values as $value) {
            if (! $value instanceof ProductOptionValue || ! $value->option instanceof ProductOption) {
                continue;
            }

            if (preg_match('/^('.$pattern.')$/i', (string) $value->option->translate('name')) === 1) {
                return (string) $value->translate('name');
            }
        }

        return null;
    }

    private function plain(Product $product): string
    {
        $text = (string) ($product->translateAttribute('description') ?? '');

        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>', '<br />'], ' ', $text)))));
    }
}
