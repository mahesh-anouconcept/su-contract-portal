<?php

use App\Filament\Auth\Login;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

it('registers the client panel on the web guard with sign-in, password reset and required MFA, but no registration', function () {
    $panel = Filament::getPanel('portal');

    expect($panel->getPath())->toBe('')
        ->and($panel->getAuthGuard())->toBe('web')
        ->and($panel->hasLogin())->toBeTrue()
        ->and($panel->hasPasswordReset())->toBeTrue()
        ->and($panel->hasRegistration())->toBeFalse()
        ->and($panel->isMultiFactorAuthenticationRequired())->toBeTrue()
        ->and($panel->isDefault())->toBeFalse();

    $this->get('/login')->assertOk();
    $this->get('/password-reset/request')->assertOk();
    expect(Filament::getPanel('lunar')->getLoginUrl())->toEndWith('/admin');
    // No registration route exists; a guest asking for one gets the sign-in page, like any unknown address.
    expect(collect(Route::getRoutes()->getRoutes())->contains(fn ($route) => str_contains($route->uri(), 'register')))->toBeFalse();
    $this->get('/register')->assertRedirect('/login');
});

it('sends guests and staff (a different guard) to the client sign-in', function (string $identity) {
    if ($identity === 'staff') {
        $this->actingAs(staffMember(), 'staff');
    }

    $this->get('/')->assertRedirect('/login');
})->with(['guest', 'staff']);

it('is closed to every client user until roles exist', function () {
    $this->actingAs(User::factory()->create(), 'web');

    $this->get('/')->assertForbidden();
});

it('refuses client sign-in with the generic failure, even with the right password', function () {
    $user = User::factory()->create(['password' => 'correct horse battery staple']);
    usePanel('portal');

    Livewire::test(Login::class)
        ->fillForm(['email' => $user->email, 'password' => 'correct horse battery staple'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);

    $this->assertGuest('web');
});

it('brands both panels as Southern Uniforms', function (string $id) {
    usePanel($id);
    $panel = Filament::getPanel($id);

    expect($panel->getBrandName())->toBe('Southern Uniforms')
        ->and($panel->getBrandLogo())->toBe(asset('images/brand/logo.png'))
        ->and($panel->getBrandLogoHeight())->toBe('3rem')
        ->and($panel->getFavicon())->toBe(asset('images/brand/icon.png'))
        ->and($panel->getColors()['primary'][600])->toBe('#242256');

    $this->get($id === 'lunar' ? '/admin' : (string) $panel->getLoginUrl())->assertOk()->assertSee('images/brand/logo.png');
})->with(['lunar', 'portal']);
