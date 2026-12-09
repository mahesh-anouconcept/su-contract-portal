<?php

use App\Lunar\Http\DenyLunarPanelAccess;
use App\Lunar\LunarPanelServiceProvider;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\ComponentContext;
use Lunar\Admin\Filament\Resources\ProductResource\Pages\ListProducts;
use Lunar\Admin\Models\Staff;
use Spatie\Permission\Models\Permission;

it('registers the staff panel without vendor sign-in, provisioning or PDF routes', function () {
    $panel = Filament::getPanel('lunar');
    expect($panel->getAuthGuard())->toBe('staff')
        ->and($panel->hasLogin())->toBeFalse()
        ->and(Route::has('lunar.pdf.download'))->toBeFalse()
        ->and(Route::has('filament.lunar.auth.login'))->toBeFalse()
        ->and(Artisan::all())->not->toHaveKey('lunar:create-admin')
        ->and(Artisan::all())->not->toHaveKey('lunar:install')
        ->and(Staff::count())->toBe(0);
});

it('refuses panel and resource access even for a staff admin', function (string $identity) {
    if ($identity === 'client') {
        $this->actingAs(User::factory()->create(), 'web');
    }
    if ($identity === 'staff') {
        $staff = Staff::factory()->create(['admin' => true]);
        $staff->givePermissionTo('catalog:manage-products');
        $this->actingAs($staff, 'staff');
    }

    $this->get('/lunar')->assertForbidden();
    $this->get('/lunar/products')->assertForbidden();
    $this->get('/lunar/products/100/edit')->assertForbidden();
    $this->get('/lunar/login')->assertNotFound();
    $this->get('/lunar/pdf/download')->assertNotFound();
    $original = request();
    $panelRequest = Request::create(url('/lunar/products'));
    $route = Route::getRoutes()->match($panelRequest);
    $panelRequest->setRouteResolver(fn () => $route);
    app()->instance('request', $panelRequest);
    Filament::setCurrentPanel(Filament::getPanel('lunar'));

    try {
        $component = Livewire::new(ListProducts::class);
        $context = new ComponentContext($component);
        \Livewire\trigger('dehydrate', $component, $context);
        $snapshot = Livewire::snapshot($component, $context);
    } finally {
        app()->instance('request', $original);
        Filament::setCurrentPanel(null);
    }

    $this->postJson(Livewire::getUpdateUri(), ['components' => [[
        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        'updates' => [],
        'calls' => [],
    ]]], ['X-Livewire' => 'true'])->assertForbidden();

    expect(Gate::allows('access-lunar-staff-panel'))->toBeFalse()
        ->and(Livewire::getPersistentMiddleware())->toContain(DenyLunarPanelAccess::class);
})->with(['guest', 'client', 'staff']);

it('denies authorized vendor staff independently at the panel gate', function () {
    $this->actingAs(Staff::factory()->create(['admin' => true]), 'staff');
    $this->withoutMiddleware(DenyLunarPanelAccess::class);

    $this->get('/lunar/products')->assertForbidden();
});

it('refuses generic Filament staff provisioning', function () {
    expect(fn () => Artisan::call('make:filament-user', ['--panel' => 'lunar', '--no-interaction' => true]))
        ->toThrow(AuthorizationException::class);
    expect(Staff::count())->toBe(0);
});

it('refuses to store a permission that would open the locked panel through the gate', function (string $name) {
    expect(fn () => Permission::query()->create(['name' => $name, 'guard_name' => 'staff']))
        ->toThrow(LogicException::class, 'reserved');
})->with(LunarPanelServiceProvider::RESERVED_ABILITIES);
