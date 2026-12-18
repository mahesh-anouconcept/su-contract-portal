<?php

use App\Auth\PanelAccess;
use Filament\Facades\Filament;

/*
 * A signed-out visitor must not learn which addresses exist (OWASP ASVS 4.0 V8.3 / WSTG-INFO-04 route
 * enumeration): an unknown address gets the same answer as a real one, the panel's sign-in page.
 * Signed-in people still get a plain 404.
 */

it('sends a signed-out visitor from an unknown staff address to the staff sign-in, exactly like a real one', function () {
    $real = $this->get('/admin/contract-builder');
    $unknown = $this->get('/admin/abc');
    $deep = $this->get('/admin/abc/def/123');

    $login = Filament::getPanel('lunar')->getLoginUrl();
    $real->assertRedirect($login);
    $unknown->assertRedirect($login);
    $deep->assertRedirect($login);
});

it('sends a signed-out visitor from an unknown client address to the client sign-in', function () {
    $this->get('/abc')->assertRedirect(Filament::getPanel(PanelAccess::CLIENT_PANEL)->getLoginUrl());
    $this->get('/abc/def')->assertRedirect(Filament::getPanel(PanelAccess::CLIENT_PANEL)->getLoginUrl());
});

it('still gives signed-in staff a plain 404 for an unknown staff address', function () {
    signedIn(staffMember());

    $this->get('/admin/abc')->assertNotFound();
});

it('still gives a signed-in client person a plain 404 for an unknown address', function () {
    actAs(clientWorld()['owner']);

    $this->get('/abc')->assertNotFound();
});

it('never redirects a JSON request or a write to an unknown address', function () {
    $this->getJson('/admin/abc')->assertNotFound();
    $this->post('/admin/abc')->assertStatus(405);
});
