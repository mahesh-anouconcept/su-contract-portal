<?php

namespace App\Filament\Staff\Search;

use App\Auth\StaffContracts;
use App\Filament\Staff\Pages\ContractHub;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Filament\Staff\Pages\PersonRecord;
use App\Filament\Staff\Resources\Products\ProductResource;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Orders\StaffOrderReader;
use Filament\GlobalSearch\GlobalSearchResult;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\Contracts\GlobalSearchProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * The top bar search (Figma "Search orders, people, products…", ⌘K). It asks the same staff readers as the lists
 * the results open, so a person finds only orders, people and contracts inside the contracts they may see, and only
 * for a kind of record whose page they may open (the page's own canAccess()). Products are the global catalogue:
 * a product shows when the person may open the product screen and the product policy allows it. Each kind
 * shows at most five results, and a term shorter than two characters finds nothing.
 */
final class StaffSearchProvider implements GlobalSearchProvider
{
    private const PER_KIND = 5;

    public function getResults(string $query): ?GlobalSearchResults
    {
        $query = trim(mb_substr($query, 0, 100));

        if (mb_strlen($query) < 2) {
            return null;
        }

        $results = GlobalSearchResults::make();

        foreach ([['Orders', $this->orders($query)], ['People', $this->people($query)], ['Contracts', $this->contracts($query)], ['Products', $this->products($query)]] as [$label, $found]) {
            if ($found !== []) {
                $results->category($label, $found);
            }
        }

        return $results;
    }

    /** @return list<GlobalSearchResult> */
    private function orders(string $term): array
    {
        if (! OrdersDesk::canAccess()) {
            return [];
        }

        $reader = app(StaffOrderReader::class);

        return $reader->matching($reader->orders(), $term)->orderByDesc('order_details.order_id')->limit(self::PER_KIND)->get()
            ->map(fn (OrderDetail $order): GlobalSearchResult => new GlobalSearchResult('Order #'.$order->order_id, OrderDeskRecord::getUrl(['contract' => $order->contract->slug, 'orderId' => $order->order_id]), [
                'Contract' => (string) $order->contract?->name,
                'Placed by' => (string) $order->buyer?->user?->name,
            ]))->all();
    }

    /** @return list<GlobalSearchResult> */
    private function people(string $term): array
    {
        if (! PeopleDirectory::canAccess()) {
            return [];
        }

        $reader = app(StaffOrderReader::class);

        return $reader->matchingPeople($reader->memberships(), $term)->orderBy('contract_user.id', 'desc')->limit(self::PER_KIND)->get()
            ->map(fn (Membership $person): GlobalSearchResult => new GlobalSearchResult((string) $person->user?->name, PersonRecord::getUrl(['contract' => $person->contract->slug, 'personId' => $person->id]), [
                'Contract' => (string) $person->contract?->name,
            ]))->all();
    }

    /** @return list<GlobalSearchResult> */
    private function contracts(string $term): array
    {
        if (! ContractList::canAccess() || ! ContractHub::canAccess()) {
            return [];
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        return StaffContracts::query()->where(fn (Builder $match) => $match->whereLike('name', $like)->orWhereLike('client_name', $like))
            ->orderBy('name')->limit(self::PER_KIND)->get()
            ->map(fn ($contract): GlobalSearchResult => new GlobalSearchResult($contract->name, ContractHub::getUrl(['contract' => $contract->slug]), ['Status' => $contract->status->label()]))->all();
    }

    /** @return list<GlobalSearchResult> */
    private function products(string $term): array
    {
        if (! ProductResource::canAccess()) {
            return [];
        }

        $locale = app()->getLocale();
        $like = '%'.addcslashes($term, '%_\\').'%';

        return Product::query()->where(fn (Builder $match) => $match->whereLike("attribute_data->name->value->{$locale}", $like)
            ->orWhereIn('id', ProductVariant::query()->whereLike('sku', $like)->select('product_id')->toBase()))
            ->orderByDesc('id')->limit(self::PER_KIND)->get()
            ->filter(fn (Product $product): bool => Gate::allows('view', $product))
            ->map(fn (Product $product): GlobalSearchResult => new GlobalSearchResult((string) $product->translateAttribute('name'), ProductResource::getUrl('edit', ['record' => $product])))
            ->values()->all();
    }
}
