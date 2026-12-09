<?php

use App\Lunar\LunarCoreServiceProvider;
use App\Lunar\LunarPanelServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\Filament\ClientPanelProvider;

return [
    AppServiceProvider::class,
    LunarCoreServiceProvider::class,
    LunarPanelServiceProvider::class,
    ClientPanelProvider::class,
];
