<?php

namespace App\Lunar;

use App\Lunar\Models\Cart;
use App\Lunar\Models\CartLine;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Media;
use App\Lunar\Models\Order;
use App\Lunar\Models\OrderAddress;
use App\Lunar\Models\OrderLine;
use App\Lunar\Models\Price;
use App\Lunar\Models\Product as AuditedProduct;
use App\Lunar\Models\ProductVariant as AuditedVariant;
use App\Lunar\Models\Transaction;
use App\Models\Contract;
use App\Models\Scopes\ContractScope;
use Closure;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Lunar\Base\Traits\HasChannels;
use Lunar\Base\Traits\HasCustomerGroups;
use Lunar\Console\InstallLunar;
use Lunar\Facades\ModelManifest;
use Lunar\Listeners\CartSessionAuthListener;
use Lunar\LunarServiceProvider;
use Lunar\Models\Cart as LunarCart;
use Lunar\Models\CartLine as LunarCartLine;
use Lunar\Models\Collection;
use Lunar\Models\Contracts\Cart as CartContract;
use Lunar\Models\Contracts\CartLine as CartLineContract;
use Lunar\Models\Contracts\CustomerGroup as CustomerGroupContract;
use Lunar\Models\Contracts\Order as OrderContract;
use Lunar\Models\Contracts\OrderAddress as OrderAddressContract;
use Lunar\Models\Contracts\OrderLine as OrderLineContract;
use Lunar\Models\Contracts\Price as PriceContract;
use Lunar\Models\Contracts\Product as ProductContract;
use Lunar\Models\Contracts\ProductVariant as ProductVariantContract;
use Lunar\Models\Contracts\Transaction as TransactionContract;
use Lunar\Models\Currency;
use Lunar\Models\CustomerGroup as LunarCustomerGroup;
use Lunar\Models\Discount;
use Lunar\Models\Order as LunarOrder;
use Lunar\Models\OrderAddress as LunarOrderAddress;
use Lunar\Models\OrderLine as LunarOrderLine;
use Lunar\Models\Price as LunarPrice;
use Lunar\Models\Product;
use Lunar\Models\ProductVariant;
use Lunar\Models\Transaction as LunarTransaction;
use Lunar\Observers\CurrencyObserver;
use Lunar\Observers\MediaObserver;
use Lunar\Observers\PriceObserver;
use Lunar\Observers\ProductObserver;
use ReflectionClass;
use ReflectionFunction;
use Spatie\MediaLibrary\MediaCollections\Models\Media as SpatieMedia;

final class LunarCoreServiceProvider extends LunarServiceProvider
{
    public function register(): void
    {
        parent::register();

        // Set before any provider boots, so Spatie's observer (which deletes the files) attaches to our audited class.
        config(['media-library.media_model' => Media::class]);
    }

    public function boot(): void
    {
        config(['scout.driver' => 'null']);

        // Lunar's URL generator inserts unaudited lunar_urls rows (and fails with no default language). The portal has no storefront URLs.
        config(['lunar.urls.generator' => null]);

        ModelManifest::replace(CustomerGroupContract::class, CustomerGroup::class);
        ModelManifest::replace(PriceContract::class, Price::class);
        ModelManifest::replace(CartContract::class, Cart::class);
        ModelManifest::replace(CartLineContract::class, CartLine::class);
        ModelManifest::replace(OrderContract::class, Order::class);
        ModelManifest::replace(OrderLineContract::class, OrderLine::class);
        ModelManifest::replace(OrderAddressContract::class, OrderAddress::class);
        ModelManifest::replace(TransactionContract::class, Transaction::class);
        ModelManifest::replace(ProductContract::class, AuditedProduct::class);
        ModelManifest::replace(ProductVariantContract::class, AuditedVariant::class);

        parent::boot();

        // Lunar's base query() uses the base class's scopes, even when it hydrates the override.
        LunarCustomerGroup::addGlobalScope(new ContractScope);
        LunarPrice::addGlobalScope(new ContractScope);
        LunarCart::addGlobalScope(new ContractScope);
        LunarCartLine::addGlobalScope(new ContractScope);
        LunarOrder::addGlobalScope(new ContractScope);
        LunarOrderLine::addGlobalScope(new ContractScope);
        LunarOrderAddress::addGlobalScope(new ContractScope);
        LunarTransaction::addGlobalScope(new ContractScope);
        $this->refuseBaseClassWrites([
            LunarPrice::class => Price::class, LunarCustomerGroup::class => CustomerGroup::class,
            LunarCart::class => Cart::class, LunarCartLine::class => CartLine::class,
            LunarOrder::class => Order::class, LunarOrderLine::class => OrderLine::class, LunarOrderAddress::class => OrderAddress::class,
            LunarTransaction::class => Transaction::class,
            Product::class => AuditedProduct::class, ProductVariant::class => AuditedVariant::class,
            SpatieMedia::class => Media::class,
        ]);

        // Carts belong to a contract member, never to a session: no guest cart is attached or merged at sign-in.
        $this->removeListener(Login::class, fn (mixed $listener): bool => $listener === [CartSessionAuthListener::class, 'login']);
        $this->removeListener(Logout::class, fn (mixed $listener): bool => $listener === [CartSessionAuthListener::class, 'logout']);

        Contract::saved(function (Contract $contract): void {
            if (Schema::hasColumn('lunar_customer_groups', 'contract_id')) {
                CustomerGroup::provisionFor($contract);
            }
        });

        $trait = new ReflectionClass(HasCustomerGroups::class);
        foreach ([Product::class, AuditedProduct::class, Collection::class, Discount::class] as $model) {
            $this->removeListener('eloquent.created: '.$model, fn (mixed $listener): bool => $listener instanceof Closure
                && (new ReflectionFunction($listener))->getFileName() === $trait->getFileName());
        }

        // New products are not attached to channels (unaudited pivot rows); the portal sells through contracts, not channels.
        // Lunar's product observer also bulk-deletes associations when a product is archived. Neither is used here.
        $channels = new ReflectionClass(HasChannels::class);
        foreach ([Product::class, AuditedProduct::class] as $model) {
            $this->removeListener('eloquent.created: '.$model, fn (mixed $listener): bool => $listener instanceof Closure
                && (new ReflectionFunction($listener))->getFileName() === $channels->getFileName());
            $this->removeListener('eloquent.deleting: '.$model, fn (mixed $listener): bool => $listener === ProductObserver::class.'@deleting');
        }

        // Lunar's currency-sync observer can queue writes after the contract context has ended.
        foreach (['created', 'updated'] as $event) {
            $this->removeListener("eloquent.{$event}: ".Price::class, fn (mixed $listener): bool => $listener === PriceObserver::class.'@'.$event);
        }

        foreach (['created', 'deleting'] as $event) {
            $this->removeListener("eloquent.{$event}: ".Currency::class, fn (mixed $listener): bool => $listener === CurrencyObserver::class.'@'.$event);
        }

        // Native primary-image maintenance quietly updates other media records.
        foreach (['created', 'updated', 'deleted'] as $event) {
            $this->removeListener("eloquent.{$event}: ".config('media-library.media_model'), fn (mixed $listener): bool => $listener === MediaObserver::class.'@'.$event);
        }
    }

    /**
     * Lunar's base Price and CustomerGroup classes have none of our contract guards or auditing.
     * Any save or delete through them is refused; only our subclasses may write. Bulk writes through
     * the base classes' query() are kept out of app code by an arch test.
     *
     * @param  array<class-string, class-string>  $guarded  base class => our subclass
     */
    private function refuseBaseClassWrites(array $guarded): void
    {
        $dispatcher = $this->app->make(Dispatcher::class);

        foreach ($guarded as $base => $ours) {
            foreach (['saving', 'deleting'] as $event) {
                $dispatcher->listen("eloquent.{$event}: {$base}", function (object $model) use ($ours): void {
                    if (! $model instanceof $ours) {
                        throw new LogicException('Write '.$model::class.' records through '.$ours.' so they are contract-checked and audited.');
                    }
                });
            }
        }
    }

    protected function registerStateListeners(): void
    {
        // These callbacks convert legacy Lunar data and can bulk-edit audited records on every deploy.
        // The portal adopts Lunar on a fresh schema. Future data changes belong in reviewed migrations.
    }

    /** @param array<class-string> $commands */
    public function commands($commands): void
    {
        parent::commands(array_diff($commands, [InstallLunar::class]));
    }

    /** @param Closure(mixed): bool $matches */
    private function removeListener(string $event, Closure $matches): void
    {
        $dispatcher = $this->app->make(Dispatcher::class);
        $listeners = $dispatcher->getRawListeners()[$event] ?? [];
        $dispatcher->forget($event);

        foreach ($listeners as $listener) {
            if (! $matches($listener)) {
                $dispatcher->listen($event, $listener);
            }
        }
    }
}
