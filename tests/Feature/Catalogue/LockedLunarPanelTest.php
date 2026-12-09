<?php

use App\Lunar\Http\StaffPanelAccess;
use App\Lunar\LunarPanelServiceProvider;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Livewire\Mechanisms\HandleComponents\ComponentContext;
use Lunar\Admin\Filament\Pages\Dashboard;
use Lunar\Admin\Filament\Resources\ProductResource\Pages\ListProducts;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Customer;
use Spatie\Permission\Models\Permission;

/** Posts a Livewire update for a component first rendered on the given panel page. */
function lunarLivewireUpdate(string $component, string $path): TestResponse
{
    $original = request();
    $panelRequest = Request::create(url($path));
    $route = Route::getRoutes()->match($panelRequest);
    $panelRequest->setRouteResolver(fn () => $route);
    app()->instance('request', $panelRequest);
    Filament::setCurrentPanel(Filament::getPanel('lunar'));

    try {
        $instance = Livewire::new($component);
        $context = new ComponentContext($instance);
        \Livewire\trigger('dehydrate', $instance, $context);
        $snapshot = Livewire::snapshot($instance, $context);
    } finally {
        app()->instance('request', $original);
        Filament::setCurrentPanel(null);
    }

    return test()->postJson(Livewire::getUpdateUri(), ['components' => [[
        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        'updates' => [],
        'calls' => [],
    ]]], ['X-Livewire' => 'true']);
}

it('registers the staff panel with sign-in, password reset and required MFA, but no registration, profile, provisioning or PDF routes', function () {
    $panel = Filament::getPanel('lunar');

    expect($panel->getAuthGuard())->toBe('staff')
        ->and($panel->hasLogin())->toBeTrue()
        ->and($panel->hasPasswordReset())->toBeTrue()
        ->and($panel->getAuthPasswordBroker())->toBe('staff')
        ->and($panel->hasRegistration())->toBeFalse()
        ->and($panel->hasProfile())->toBeFalse()
        ->and($panel->isMultiFactorAuthenticationRequired())->toBeTrue()
        ->and(Route::has('lunar.pdf.download'))->toBeFalse()
        ->and(Artisan::all())->not->toHaveKey('lunar:create-admin')
        ->and(Artisan::all())->not->toHaveKey('lunar:install')
        ->and(Livewire::getPersistentMiddleware())->toContain(StaffPanelAccess::class);

    $this->get('/lunar/register')->assertNotFound();
    $this->get('/lunar/pdf/download')->assertNotFound();
});

it('sends guests and client users to the staff sign-in, and refuses their Livewire updates', function (string $identity) {
    if ($identity === 'client') {
        $this->actingAs(User::factory()->create(), 'web');
    }

    $this->get('/lunar')->assertRedirect('/lunar/login');
    $this->get('/lunar/products')->assertRedirect('/lunar/login');
    $this->get('/lunar/products/100/edit')->assertRedirect('/lunar/login');
    lunarLivewireUpdate(ListProducts::class, '/lunar/products')->assertUnauthorized();
})->with(['guest', 'client']);

it('refuses staff who are not activated admins, even with a stored catalogue permission', function (array $attributes) {
    $staff = staffMember($attributes);
    $staff->givePermissionTo('catalog:manage-products');
    $this->actingAs($staff, 'staff');

    $this->get('/lunar')->assertForbidden();
    $this->get('/lunar/products')->assertForbidden();
    $this->get('/lunar/multi-factor-authentication/set-up')->assertForbidden();
    lunarLivewireUpdate(ListProducts::class, '/lunar/products')->assertForbidden();
})->with([
    'non-admin staff' => [['admin' => false]],
    'pending admin' => [['activated_at' => null]],
]);

it('sends an admin without MFA to set it up before anything else', function () {
    $this->actingAs(staffMember(mfa: false), 'staff');

    $this->get('/lunar')->assertRedirect('/lunar/multi-factor-authentication/set-up');
    $this->get('/lunar/products')->assertRedirect('/lunar/multi-factor-authentication/set-up');
    $this->get('/lunar/multi-factor-authentication/set-up')->assertOk();
    lunarLivewireUpdate(ListProducts::class, '/lunar/products')->assertForbidden();
    lunarLivewireUpdate(Dashboard::class, '/lunar')->assertForbidden();
});

it('opens only the empty dashboard to an admin with MFA; every resource route stays locked, even with a stored permission', function () {
    $staff = staffMember();
    $staff->givePermissionTo('catalog:manage-products');
    $this->actingAs($staff, 'staff');

    $this->get('/lunar')->assertOk();
    $this->get('/lunar/products')->assertForbidden();
    $this->get('/lunar/products/100/edit')->assertForbidden();
    $this->get('/lunar/staff')->assertForbidden();
    $this->get('/lunar/activities')->assertForbidden();
    lunarLivewireUpdate(ListProducts::class, '/lunar/products')->assertForbidden();

    expect((new Dashboard)->getWidgets())->toBe([]);
});

it('denies the panel gate to anyone but an activated staff admin', function () {
    expect(Gate::forUser(staffMember(['admin' => false]))->allows('access-lunar-staff-panel'))->toBeFalse()
        ->and(Gate::forUser(staffMember(['activated_at' => null]))->allows('access-lunar-staff-panel'))->toBeFalse()
        ->and(Gate::forUser(User::factory()->create())->allows('access-lunar-staff-panel'))->toBeFalse()
        ->and(Gate::forUser(staffMember())->allows('access-lunar-staff-panel'))->toBeTrue();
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

it('offers no global search or database notifications that could read records from an allowed page', function () {
    $staff = staffMember();
    $staff->givePermissionTo('sales:manage-customers');
    Customer::factory()->create(['first_name' => 'Zebedee', 'last_name' => 'Zebedee']);
    $this->actingAs($staff, 'staff');

    $panel = Filament::getPanel('lunar');
    expect($panel->getGlobalSearchProvider())->toBeNull()
        ->and($panel->hasDatabaseNotifications())->toBeFalse();

    foreach (['/lunar' => $staff, '/lunar/multi-factor-authentication/set-up' => staffMember(mfa: false)] as $path => $viewer) {
        $this->flushSession();
        $this->actingAs($viewer, 'staff');
        $html = $this->get($path)->assertOk()->assertDontSee('Zebedee')->getContent();

        preg_match_all('/wire:snapshot="([^"]+)"/', (string) $html, $matches);
        $components = array_map(fn (string $snapshot): string => json_decode(html_entity_decode($snapshot), true)['memo']['name'], $matches[1]);

        // Flash notifications, the sidebar (menu labels only), the user menu (sign-out) and the page itself; nothing that searches records.
        expect(array_diff($components, ['filament.livewire.notifications', 'filament.livewire.sidebar', 'filament.livewire.simple-user-menu', 'lunar.admin.filament.pages.dashboard', 'app.filament.auth.set-up-required-multi-factor-authentication', 'filament.auth.multi-factor.pages.set-up-required-multi-factor-authentication']))->toBe([]);
    }
});
