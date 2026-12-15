<?php

use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrderPackingSlip;
use App\Filament\Staff\Pages\PersonRecord;

/*
 * CB1 C10: every record lives inside its contract: /admin/contracts/{slug}/orders/{id}, .../people/{id}, and so on. The page shows the
 * shared contract header with the tab of its kind marked. The old address (record in the query) answers 302. An address that names
 * the wrong contract is 404, so a record never opens under another contract.
 */

beforeEach(function () {
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    $this->personA = $this->w['a']['eastUser'];
});

it('shows an order inside its contract with the shared header and the Orders tab marked', function () {
    signedIn(superAdmin());

    $html = $this->get("/admin/contracts/{$this->a->slug}/orders/{$this->w['orderA']}")->assertOk()->assertSeeHtml('data-test="record-area-header"')->getContent();

    expect($html)->toMatch('/data-tab="orders"[^>]*aria-current="page"/');
});

it('shows a person inside their contract with the People tab marked', function () {
    signedIn(superAdmin());

    $html = $this->get("/admin/contracts/{$this->a->slug}/people/{$this->personA->id}")->assertOk()->assertSeeHtml('data-test="record-area-header"')->getContent();

    expect($html)->toMatch('/data-tab="people"[^>]*aria-current="page"/');
});

it('answers each old record address with a 302 to the record inside its contract', function () {
    signedIn(superAdmin());

    $this->get("/admin/order-desk/order?order={$this->w['orderA']}")->assertStatus(302)->assertRedirect("/admin/contracts/{$this->a->slug}/orders/{$this->w['orderA']}");
    $this->get("/admin/order-desk/packing-slip?order={$this->w['orderB']}")->assertStatus(302)->assertRedirect("/admin/contracts/{$this->b->slug}/orders/{$this->w['orderB']}/packing-slip");
    $this->get("/admin/people-directory/person?membership={$this->personA->id}")->assertStatus(302)->assertRedirect("/admin/contracts/{$this->a->slug}/people/{$this->personA->id}");
});

it('gives 404 when the address names another contract than the record belongs to, and for a missing record', function () {
    signedIn(superAdmin());

    $this->get("/admin/contracts/{$this->b->slug}/orders/{$this->w['orderA']}")->assertNotFound();
    $this->get("/admin/contracts/{$this->b->slug}/orders/{$this->w['orderA']}/packing-slip")->assertNotFound();
    $this->get("/admin/contracts/{$this->b->slug}/people/{$this->personA->id}")->assertNotFound();
    $this->get("/admin/contracts/{$this->a->slug}/orders/999999")->assertNotFound();
    $this->get('/admin/contracts/no-such-contract/orders/'.$this->w['orderA'])->assertNotFound();
});

it('keeps /people/addresses a page of the contract, not a person', function () {
    signedIn(superAdmin());

    $this->get("/admin/contracts/{$this->a->slug}/people/addresses")->assertOk();
});

it('builds a record link from the open contract, and from the record given', function () {
    signedIn(superAdmin());

    expect(OrderDeskRecord::getUrl(['contract' => $this->a->slug, 'orderId' => 5]))->toEndWith("/admin/contracts/{$this->a->slug}/orders/5")
        ->and(PersonRecord::getUrl(['contract' => $this->a->slug, 'personId' => 7]))->toEndWith("/admin/contracts/{$this->a->slug}/people/7")
        ->and(OrderPackingSlip::getUrl(['contract' => $this->a->slug, 'batchId' => 9]))->toEndWith("/admin/contracts/{$this->a->slug}/orders/batches/9/packing-slip");
});
