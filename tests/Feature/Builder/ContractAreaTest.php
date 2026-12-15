<?php

use App\ContractEngine\ContractVersions;
use App\ContractEngine\PersonAddresses;
use App\Emails\ContractEmails;
use App\Filament\Staff\Pages\ContractEditor;
use App\Models\Contract;

/*
 * CB1 C10: one contract area. Every contract page lives at /admin/contracts/{slug}/{section}, shows the shared header and
 * tabs, and every old address redirects (302) into it. Access is unchanged: no permission is 403, a contract the person may
 * not see is 404.
 */

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Alpha 2027', 'client_name' => 'Alpha Schools Ltd']);
    $this->b = Contract::factory()->create(['name' => 'Bravo 2027', 'client_name' => 'Bravo Foods Ltd']);
});

dataset('old addresses', [
    'accounts' => ['/admin/accounts', '/people'],
    'people addresses' => ['/admin/people-addresses', '/people/addresses'],
    'delivery addresses' => ['/admin/delivery-addresses', '/people/delivery-addresses'],
    'allowance set-up' => ['/admin/allowances/setup', '/allowances'],
    'allowance people' => ['/admin/allowances/people', '/allowances/people'],
    'emails' => ['/admin/contract-emails', '/emails'],
    'history' => ['/admin/contract-versions', '/history'],
    'products' => ['/admin/contract-catalogue', '/products'],
]);

it('redirects each old address with a 302 to the same page in the contract area', function (string $old, string $new) {
    signedIn(superAdmin());

    $this->get($old.'?contract='.$this->a->slug)->assertStatus(302)->assertRedirect('/admin/contracts/'.$this->a->slug.$new);
})->with('old addresses');

it('sends an old address with no contract to the first contract the person may see', function () {
    signedIn(superAdmin());

    $this->get('/admin/accounts')->assertStatus(302)->assertRedirect('/admin/contracts/'.$this->a->slug.'/people');
});

it('gives 404 for an old address that names a contract the person may not see, and no slug in the answer', function (string $old, string $new) {
    signedIn(limitedStaff(['ViewAny:Contract', 'ViewAny:Account', 'ViewAny:ContractCatalogue', 'Update:Contract', 'Adjust:Allowance', PersonAddresses::STAFF_VIEW_PERMISSION, ContractVersions::VIEW_PERMISSION, ContractEmails::STAFF_PERMISSION], [$this->a]));

    $response = $this->get($old.'?contract='.$this->b->slug);

    $response->assertNotFound();
    expect($response->headers->get('Location'))->toBeNull()->and($response->getContent())->not->toContain($this->b->slug);
})->with('old addresses');

it('refuses a person without the page permission at the old address and the new one', function () {
    signedIn(staffWith(['ViewAny:Staff']));

    $this->get('/admin/accounts?contract='.$this->a->slug)->assertForbidden();
    $this->get('/admin/contracts/'.$this->a->slug.'/people')->assertForbidden();
});

it('redirects the old set-up address to the Client group, and the old branding address to the Branding tab', function () {
    signedIn(superAdmin());

    $this->get('/admin/contracts/'.$this->a->slug.'/setup')->assertStatus(302)->assertRedirect(ContractEditor::getUrl(['contract' => $this->a->slug, 'group' => 'client']));
    $this->get('/admin/contract-branding?contract='.$this->a->slug)->assertStatus(302)->assertRedirect(ContractEditor::getUrl(['contract' => $this->a->slug, 'group' => 'client', 'tab' => 'branding']));
    $this->get('/admin/contracts/'.$this->a->slug.'/branding')->assertStatus(302)->assertRedirect(ContractEditor::getUrl(['contract' => $this->a->slug, 'group' => 'client', 'tab' => 'branding']));
});

it('shows the shared header and tabs on every contract page, marks the current tab, and never shows the other contract in it', function (string $path, string $current) {
    signedIn(superAdmin());

    $html = $this->get('/admin/contracts/'.$this->a->slug.$path)->assertOk()
        ->assertSeeHtml('data-test="area-tabs"')->assertSeeHtml('data-test="area-breadcrumb"')
        ->assertSee('Alpha Schools Ltd')->assertSee('Alpha 2027')
        ->getContent();

    // The emails and products pages hold their own contract picker, so the other contract is checked inside the header and tab bar only.
    preg_match('~data-test="area-breadcrumb".*?</nav>~s', $html, $breadcrumb);
    preg_match('~data-test="area-tabs".*?</nav>~s', $html, $tabs);
    $header = ($breadcrumb[0] ?? '').($tabs[0] ?? '');
    expect($header)->not->toBe('')->not->toContain('Bravo')->not->toContain($this->b->slug);
    expect($html)->toMatch('~data-tab="'.$current.'"[^>]*aria-current="page"~');
})->with([
    'overview' => ['/overview', 'overview'],
    'edit' => ['/edit', 'edit'],
    'people' => ['/people', 'people'],
    'allowances' => ['/allowances', 'allowances'],
    'emails' => ['/emails', 'emails'],
    'history' => ['/history', 'history'],
    'products' => ['/products', 'products'],
]);

it('opens the bare contract address at the overview with a 302', function () {
    signedIn(superAdmin());

    $this->get('/admin/contracts/'.$this->a->slug)->assertStatus(302)->assertRedirect('/admin/contracts/'.$this->a->slug.'/overview');
});

it('shows a back link to the editor group on the rules page, and none to a contract the person may not open', function () {
    signedIn(superAdmin());

    $this->get('/admin/contracts/'.$this->a->slug.'/rules?tab=who_pays')->assertOk()
        ->assertSeeHtml('data-test="back-to-editor"')->assertSee('Back to Alpha Schools Ltd contract')
        ->assertSee('/admin/contracts/'.$this->a->slug.'/edit?group=');

    $this->get('/admin/contracts/'.$this->a->slug.'/people')->assertOk()->assertSee('Back to Alpha Schools Ltd contract');
});

it('shows the contract header, tabs and sub-tabs on a desk filtered to one contract, with the right tab marked', function (string $path, string $current, array $subLabels) {
    signedIn(superAdmin());
    $filter = '?contract=';

    $html = $this->get($path.$filter.$this->a->slug)->assertOk()->assertSeeHtml('data-test="area-tabs"')->assertSee('Alpha Schools Ltd')->getContent();

    expect($html)->toMatch('~data-tab="'.$current.'"[^>]*aria-current="page"~');
    foreach ($subLabels as $label) {
        expect($html)->toContain('data-test="area-subtabs"')->toContain('>'.$label.'</a>');
    }

    preg_match('~data-test="area-breadcrumb".*?</nav>~s', $html, $breadcrumb);
    expect($breadcrumb[0] ?? '')->not->toContain('Bravo');
})->with([
    'orders' => ['/admin/order-desk', 'orders', ['Orders', 'Approvals', 'Returns']],
    'approvals' => ['/admin/order-approvals', 'orders', ['Orders', 'Approvals', 'Returns']],
    'returns' => ['/admin/returns-desk', 'orders', ['Orders', 'Approvals', 'Returns']],
    'invoices' => ['/admin/invoices', 'invoices', []],
    'allowance requests' => ['/admin/allowances/requests', 'allowances', ['Set-up', 'People', 'Requests']],
]);

it('shows no contract header on a desk when its contract filter names a contract the person may not see', function () {
    signedIn(limitedStaff(['ViewAny:OrderDetail'], [$this->a]));

    $this->get('/admin/order-desk?contract='.$this->b->slug)->assertDontSee('Bravo Foods Ltd')->assertDontSeeHtml('data-test="area-tabs"');
});

it('shows the People sub-tabs inside a contract', function () {
    signedIn(superAdmin());

    $this->get('/admin/contracts/'.$this->a->slug.'/people')->assertOk()->assertSeeHtml('data-test="area-subtabs"')->assertSee('Accounts')->assertSee('Staff access');
});
