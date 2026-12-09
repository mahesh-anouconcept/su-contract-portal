<?php

namespace App\Lunar;

use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Price;
use App\Models\Contract;
use App\Models\Scopes\ContractScope;
use Closure;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Schema;
use Lunar\Base\Traits\HasCustomerGroups;
use Lunar\Console\InstallLunar;
use Lunar\Facades\ModelManifest;
use Lunar\LunarServiceProvider;
use Lunar\Models\Contracts\CustomerGroup as CustomerGroupContract;
use Lunar\Models\Contracts\Price as PriceContract;
use Lunar\Models\Currency;
use Lunar\Models\CustomerGroup as LunarCustomerGroup;
use Lunar\Models\Price as LunarPrice;
use Lunar\Models\Product;
use Lunar\Observers\CurrencyObserver;
use Lunar\Observers\MediaObserver;
use Lunar\Observers\PriceObserver;
use ReflectionClass;
use ReflectionFunction;

final class LunarCoreServiceProvider extends LunarServiceProvider
{
    public function boot(): void
    {
        config(['scout.driver' => 'null']);

        ModelManifest::replace(CustomerGroupContract::class, CustomerGroup::class);
        ModelManifest::replace(PriceContract::class, Price::class);

        parent::boot();

        // Lunar's base query() uses the base class's scopes, even when it hydrates the override.
        LunarCustomerGroup::addGlobalScope(new ContractScope);
        LunarPrice::addGlobalScope(new ContractScope);

        Contract::saved(function (Contract $contract): void {
            if (Schema::hasColumn('lunar_customer_groups', 'contract_id')) {
                CustomerGroup::provisionFor($contract);
            }
        });

        $trait = new ReflectionClass(HasCustomerGroups::class);
        $this->removeListener('eloquent.created: '.Product::class, fn (mixed $listener): bool => $listener instanceof Closure
            && (new ReflectionFunction($listener))->getFileName() === $trait->getFileName());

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
