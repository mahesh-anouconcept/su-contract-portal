<?php

use App\Lunar\LunarCoreServiceProvider;
use App\Lunar\LunarPanelServiceProvider;
use App\Payments\PaymentsServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\Filament\ClientPanelProvider;

return [
    AppServiceProvider::class,
    PaymentsServiceProvider::class,
    LunarCoreServiceProvider::class,
    LunarPanelServiceProvider::class,
    ClientPanelProvider::class,
];
