<?php

use App\Filament\Auth\Login;
use Livewire\Livewire;

it('shows the staff sign-in form at /admin itself when signed out, with no redirect', function () {
    $this->get('/admin')->assertOk()->assertSee('Sign in')->assertSee('Southern Uniforms')->assertSee('wire:submit', false);
});

it('permanently redirects /admin/login to /admin', function () {
    $this->get('/admin/login')->assertStatus(301)->assertRedirect('/admin');
});

it('keeps the intended address of a signed-out deep link through the redirect to /admin', function () {
    $this->get('/admin/orders')->assertRedirect('/admin/login');
    expect(session('url.intended'))->toEndWith('/admin/orders');

    $this->get('/admin/login')->assertStatus(301)->assertRedirect('/admin');
    expect(session('url.intended'))->toEndWith('/admin/orders');
    $this->get('/admin')->assertOk()->assertSee('Sign in');
});

it('shows the dashboard, not the sign-in form, once signed in', function () {
    signedIn(staffMember());

    $this->get('/admin')->assertOk()->assertDontSee('Use your Southern Uniforms work account.');
});

it('still sends a signed-in person without an app code to set it up', function () {
    signedIn(staffMember(mfa: false));

    $this->get('/admin')->assertRedirect('/admin/multi-factor-authentication/set-up');
});

it('answers only GET at /admin with the sign-in form: other methods are unchanged', function () {
    $this->post('/admin')->assertStatus(405);
});

it('keeps the password reset request page and its link from the sign-in form', function () {
    $this->get('/admin/password-reset/request')->assertOk();
    $this->get('/admin')->assertSee('/admin/password-reset/request', false);
});

it('signs in through the same Filament Login component, which still rejects a wrong password', function () {
    $staff = staffMember();

    Livewire::test(Login::class)
        ->fillForm(['email' => $staff->email, 'password' => 'wrong password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email']);
    $this->assertGuest('staff');
});
