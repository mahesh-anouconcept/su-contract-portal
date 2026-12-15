<?php

namespace App\Filament\Staff\Resources\Products;

use App\Audit\ActivityLog;
use App\Auth\StaffContracts;
use App\Filament\Staff\Pages\ContractCatalogue;
use App\Lunar\Models\Media;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Models\StockMovement;
use App\Lunar\Staff\Cents;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ImageWrites;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Collection;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;

/**
 * Reads everything the one-page product editor shows (Figma 18:2): gallery, options, the size by
 * colour grid, base price, the contracts selling the product and recent changes. It only reads;
 * every change on the screen goes through the audited writers in App\Lunar\Staff.
 */
final class ProductScreen
{
    public const LOW_STOCK_BELOW = 5;

    /** @var EloquentCollection<int, ProductVariant>|null */
    private ?EloquentCollection $variants = null;

    public function __construct(private readonly Product $product) {}

    /** @return EloquentCollection<int, ProductVariant> */
    public function variants(): EloquentCollection
    {
        return $this->variants ??= ProductVariant::query()->where('product_id', $this->product->getKey())->with('values.option')->orderBy('id')->get();
    }

    public function variantCount(): int
    {
        return $this->variants()->count();
    }

    /**
     * The shop contracts this person may see that sell the product, with the lowest contract price.
     * Only people allowed to see the contract catalogue see this list.
     *
     * @return list<array{id: int, name: string, initials: string, tile: string, selling: bool, price: ?string, url: string}>
     */
    public function contracts(): array
    {
        if (! Gate::allows('ViewAny:ContractCatalogue')) {
            return [];
        }

        $variantIds = $this->variants()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $rows = [];

        foreach (StaffContracts::query()->orderBy('name')->get() as $contract) {
            $overview = app(ContractCatalogueWrites::class)->overview($contract);
            $prices = array_intersect_key($overview['prices'], array_flip($variantIds));
            $rows[] = [
                'id' => (int) $contract->getKey(),
                'name' => (string) $contract->name,
                'initials' => collect(preg_split('/\s+/', trim((string) $contract->name)) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode(''),
                'tile' => (string) ($contract->brand_primary ?? '#242256'),
                'selling' => in_array((int) $this->product->getKey(), $overview['products'], true),
                'price' => $prices === [] ? null : Cents::format((int) min($prices)),
                'url' => ContractCatalogue::getUrl(['contract' => $contract->slug]),
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$b['selling'], $a['name']] <=> [$a['selling'], $b['name']]);

        return $rows;
    }

    public function contractCount(): int
    {
        return count(array_filter($this->contracts(), fn (array $row): bool => $row['selling']));
    }

    /** "last edited by Priya 11/12/2026", or null when nothing was recorded yet. */
    public function lastEdited(): ?string
    {
        $audit = app(ActivityLog::class)->forGlobalRecord($this->product)->first();

        return $audit === null ? null : ActivityLog::actorName($audit).' '.$audit->created_at?->timezone('Australia/Sydney')->format('d/m/Y');
    }

    /**
     * The gallery in display order. The first image is the main image.
     *
     * @return list<array{id: int, name: string, url: ?string}>
     */
    public function images(): array
    {
        return app(ImageWrites::class)->images($this->product)->get()
            ->map(fn (Media $media): array => ['id' => (int) $media->getKey(), 'name' => (string) $media->name, 'url' => self::imageUrl($media)])
            ->values()->all();
    }

    public static function imageUrl(Media $media): ?string
    {
        $conversion = $media->hasGeneratedConversion('small') ? 'small' : '';
        $disk = $conversion === '' ? $media->disk : $media->conversions_disk;

        if ($disk === 'public') {
            return $media->getUrl($conversion);
        }

        return Storage::disk($disk)->providesTemporaryUrls() ? $media->getTemporaryUrl(now()->addMinutes(10), $conversion) : null;
    }

    /**
     * The options the product's variants use, with each value in use.
     *
     * @return list<array{id: int, name: string, values: list<string>, valueIds: list<int>, swatches: list<?string>}>
     */
    public function options(): array
    {
        $byOption = [];

        foreach ($this->variants() as $variant) {
            foreach ($variant->values as $value) {
                $option = $value instanceof ProductOptionValue ? $value->option : null;
                if ($value instanceof ProductOptionValue && $option instanceof ProductOption) {
                    $byOption[(int) $option->getKey()]['name'] = (string) $option->translate('name');
                    $byOption[(int) $option->getKey()]['values'][(int) $value->getKey()] = [(int) $value->position, (string) $value->translate('name'), (int) $value->getKey(), self::hex($value->getAttribute('swatch_hex'))];
                }
            }
        }

        $options = [];
        foreach ($byOption as $id => $option) {
            $sorted = collect($option['values'])->sortBy(fn (array $row): int => $row[0])->values();
            $options[] = [
                'id' => $id,
                'name' => $option['name'],
                'values' => $sorted->map(fn (array $row): string => $row[1])->all(),
                'valueIds' => $sorted->map(fn (array $row): int => $row[2])->all(),
                'swatches' => $sorted->map(fn (array $row): ?string => $row[3])->all(),
            ];
        }

        return $options;
    }

    /** A stored swatch is shown only when it is exactly #RRGGBB, so it can never carry markup into a style. */
    public static function hex(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value) === 1 ? $value : null;
    }

    /**
     * The grid: the option with the most values runs down, the next across (Figma "size down, colour
     * across"). A product with one option, or none, gets a single column.
     *
     * @return array{rowOption: string, columnOption: string, columns: list<string>, swatches: list<?string>, rows: list<array{label: string, cells: list<?array{id: int, sku: string, stock: int, price: ?string, priceCents: ?int, state: string, selling: string}>}>, low: int, out: int}
     */
    public function grid(): array
    {
        $options = collect($this->options())->sortByDesc(fn (array $option): int => count($option['values']))->values();
        $rowOption = $options->get(0);
        $columnOption = $options->get(1);

        $rowValues = $rowOption['values'] ?? [''];
        $columnValues = $columnOption['values'] ?? [''];
        $cells = [];
        $low = 0;
        $out = 0;

        foreach ($this->variants() as $variant) {
            $names = [];
            foreach ($variant->values as $value) {
                if ($value instanceof ProductOptionValue) {
                    $names[(int) $value->product_option_id] = (string) $value->translate('name');
                }
            }
            $row = $rowOption === null ? '' : (string) ($names[$rowOption['id']] ?? '');
            $column = $columnOption === null ? '' : (string) ($names[$columnOption['id']] ?? '');
            $stock = (int) $variant->stock;
            // Only a count the portal tracks can run low; a warehouse-held size shows its number but never warns.
            $state = $variant->isWithdrawn() ? 'out' : (! $variant->tracksStock() ? 'in' : ($stock <= 0 ? 'out' : ($stock < self::LOW_STOCK_BELOW ? 'low' : 'in')));
            $low += $state === 'low' ? 1 : 0;
            $out += $state === 'out' ? 1 : 0;
            $cells[$row][$column] = [
                'id' => (int) $variant->getKey(),
                'sku' => (string) $variant->sku,
                'stock' => $stock,
                'price' => ($cents = $variant->basePriceCents()) === null ? null : Cents::format($cents),
                'priceCents' => $cents,
                'state' => $state,
                'selling' => $variant->isWithdrawn() ? 'unavailable' : ($variant->tracksStock() ? 'tracked' : 'warehouse'),
            ];
        }

        $rows = [];
        foreach ($rowValues as $row) {
            $rows[] = ['label' => $row, 'cells' => array_map(fn (string $column): ?array => $cells[$row][$column] ?? null, $columnValues)];
        }

        return [
            'rowOption' => $rowOption['name'] ?? 'Variant',
            'columnOption' => $columnOption['name'] ?? '',
            'columns' => $columnValues,
            'swatches' => $columnOption === null ? [''] : $columnOption['swatches'],
            'rows' => $rows,
            'low' => $low,
            'out' => $out,
        ];
    }

    /**
     * The base price card: the catalogue reference price (no contract price is applied), and what the
     * larger sizes cost extra when every variant of a value costs the same more than the cheapest.
     *
     * @return array{price: ?string, note: ?string}
     */
    public function basePrice(): array
    {
        $prices = [];
        foreach ($this->variants() as $variant) {
            if (($cents = $variant->basePriceCents()) !== null) {
                $prices[(int) $variant->getKey()] = $cents;
            }
        }

        if ($prices === []) {
            return ['price' => null, 'note' => null];
        }

        $lowest = min($prices);
        $highest = max($prices);
        $range = $highest === $lowest ? Cents::format($lowest) : Cents::format($lowest).' to '.Cents::format($highest);

        return ['price' => $range, 'note' => $this->surchargeNote($prices, $lowest)];
    }

    /** The cheapest variant's reference price in cents: the "base price" the editor shows and edits. */
    public function lowestPriceCents(): ?int
    {
        $prices = $this->variants()->map(fn (ProductVariant $variant): ?int => $variant->basePriceCents())->filter()->all();

        return $prices === [] ? null : min($prices);
    }

    public function costCents(): ?int
    {
        $cost = $this->product->getAttribute('cost_cents');

        return $cost === null ? null : (int) $cost;
    }

    /**
     * GST inside a price that includes 10% GST, in whole cents (price / 11, rounded half up).
     */
    public static function gstCents(int $priceCents): int
    {
        return intdiv($priceCents * 2 + 11, 22);
    }

    /**
     * Margin on a price that includes GST: price less cost, in dollars and as a whole percent.
     *
     * @return array{cents: int, percent: int}|null
     */
    public static function margin(?int $priceCents, ?int $costCents): ?array
    {
        if ($priceCents === null || $priceCents <= 0 || $costCents === null) {
            return null;
        }

        $cents = $priceCents - $costCents;

        return ['cents' => $cents, 'percent' => intdiv($cents * 200 + $priceCents * (($cents >= 0) ? 1 : -1), 2 * $priceCents)];
    }

    /**
     * The groups the product is in, and the groups it could still join.
     *
     * @return array{in: list<array{id: int, name: string}>, available: array<int, string>}
     */
    public function groups(): array
    {
        $names = ProductResource::groupOptions();
        $inIds = $this->product->collections()->pluck((new Collection)->getQualifiedKeyName())->map(fn (mixed $id): int => (int) $id)->all();
        $in = [];
        foreach ($inIds as $id) {
            $in[] = ['id' => $id, 'name' => $names[$id] ?? 'Group '.$id];
        }

        return ['in' => $in, 'available' => array_diff_key($names, array_flip($inIds))];
    }

    /** @param  array<int, int>  $prices */
    private function surchargeNote(array $prices, int $lowest): ?string
    {
        if (count(array_unique($prices)) < 2) {
            return null;
        }

        $extraByValue = [];
        foreach ($this->variants() as $variant) {
            $price = $prices[(int) $variant->getKey()] ?? null;
            foreach ($variant->values as $value) {
                if ($price !== null && $value instanceof ProductOptionValue && $value->option instanceof ProductOption) {
                    $extraByValue[(string) $value->option->translate('name')][(string) $value->translate('name')][] = $price - $lowest;
                }
            }
        }

        foreach ($extraByValue as $option => $values) {
            $extras = [];
            foreach ($values as $name => $diffs) {
                if (count(array_unique($diffs)) === 1 && $diffs[0] > 0) {
                    $extras[$diffs[0]][] = $name;
                }
            }
            if (count($extras) === 1) {
                $cents = (int) array_key_first($extras);

                return ucfirst(mb_strtolower($option)).'s '.$this->joined($extras[$cents]).' cost '.Cents::format($cents).' more';
            }
        }

        return 'Prices differ between variants. See the Price tab.';
    }

    /** @param  list<string>  $names */
    private function joined(array $names): string
    {
        return count($names) < 2 ? implode('', $names) : implode(', ', array_slice($names, 0, -1)).' and '.end($names);
    }

    /**
     * Newest first: product edits and stock counts, who made them and when.
     *
     * @return list<array{who: string, what: string, at: string, time: int}>
     */
    public function recent(): array
    {
        $changes = [];

        foreach (app(ActivityLog::class)->forGlobalRecord($this->product)->limit(4)->get() as $audit) {
            $changes[] = [
                'who' => ActivityLog::actorName($audit),
                'what' => ActivityLog::eventLabel($audit).' product',
                'at' => $audit->created_at?->timezone('Australia/Sydney')->format('d/m/Y') ?? '',
                'time' => (int) $audit->created_at?->getTimestamp(),
            ];
        }

        $movements = StockMovement::query()->whereIn('product_variant_id', $this->variants()->pluck('id'))->latest('id')->limit(4)->get();
        $names = Staff::query()->whereKey($movements->pluck('staff_id')->filter()->all())->get()->keyBy('id');
        $skus = $this->variants()->pluck('sku', 'id');

        foreach ($movements as $movement) {
            $staff = $names->get($movement->staff_id);
            $changes[] = [
                'who' => $staff instanceof Staff ? trim($staff->first_name.' '.$staff->last_name) : 'System',
                'what' => 'Changed '.($skus[$movement->product_variant_id] ?? 'variant').' stock '.$movement->previous_quantity.' → '.$movement->new_quantity,
                'at' => $movement->created_at?->timezone('Australia/Sydney')->format('d/m/Y') ?? '',
                'time' => (int) $movement->created_at?->getTimestamp(),
            ];
        }

        usort($changes, fn (array $a, array $b): int => $b['time'] <=> $a['time']);

        return array_slice($changes, 0, 3);
    }
}
