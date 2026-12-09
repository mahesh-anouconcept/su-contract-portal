<?php

use App\Lunar\LunarCoreServiceProvider;
use App\Lunar\LunarPanelServiceProvider;
use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    LunarCoreServiceProvider::class,
    LunarPanelServiceProvider::class,
];
