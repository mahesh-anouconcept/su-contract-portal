<?php

use App\Filament\Staff\Pages\ContractHub;
use App\Models\Contract;

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Alpha']);
    $this->b = Contract::factory()->create(['name' => 'Bravo']);
});

describe('contract pages by slug', function () {
    it('opens the hub and the builder at readable addresses', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        $this->get('/admin/contracts/alpha/overview')->assertOk()->assertSee('Alpha');
        $this->get('/admin/contracts/alpha')->assertStatus(302)->assertRedirect('/admin/contracts/alpha/overview');
        $this->get('/admin/contracts/alpha/rules')->assertOk();
    });

    it('opens other contract pages by ?contract=slug', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account']));

        $this->get('/admin/contracts/bravo/people/delivery-addresses')->assertOk();
        $this->get('/admin/contracts/bravo/products')->assertForbidden();
    });

    it('sends the old single-contract addresses to the contract area with a 302', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account']));

        $this->get('/admin/delivery-addresses?contract=bravo')->assertStatus(302)->assertRedirect('/admin/contracts/bravo/people/delivery-addresses');
    });

    it('links the contract list to the slug address', function () {
        expect(ContractHub::getUrl(['contract' => $this->a->slug]))->toEndWith('/admin/contracts/alpha/overview');
    });
});

describe('old numeric addresses', function () {
    it('redirect for good to the slug address, keeping the rest of the query', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Account']));

        $this->get("/admin/contracts/{$this->a->id}/hub?tab=people")->assertStatus(301)->assertRedirect('/admin/contracts/alpha/overview?tab=people');
        $this->get("/admin/contracts/{$this->a->id}")->assertStatus(301)->assertRedirect('/admin/contracts/alpha/rules');
        $this->get("/admin/delivery-addresses?contract={$this->b->id}")->assertStatus(301)->assertRedirect('/admin/delivery-addresses?contract=bravo');
        $this->get("/admin/contract-catalogue?contractId={$this->b->id}")->assertStatus(301)->assertRedirect('/admin/contract-catalogue?contract=bravo');
    });

    it('send a guest to sign in first, not to the slug', function () {
        $this->get("/admin/contracts/{$this->a->id}/hub")->assertRedirect('/admin');
        $this->get("/admin/delivery-addresses?contract={$this->a->id}")->assertRedirect('/admin');
    });
});

describe('a contract the person cannot open (two clients)', function () {
    beforeEach(function () {
        signedIn(limitedStaff(['ViewAny:Contract', 'ViewAny:Account', 'ViewAny:ContractCatalogue'], [$this->a]));
    });

    it('is a 404 by slug, with no redirect and no slug in the answer', function (string $path) {
        $response = $this->get($path);

        $response->assertNotFound();
        expect($response->headers->get('Location'))->toBeNull()
            ->and($response->getContent())->not->toContain('bravo');
    })->with([
        'hub' => '/admin/contracts/bravo',
        'builder' => '/admin/contracts/bravo/rules',
        'old hub address' => '/admin/contracts/bravo/hub',
        'old picker query' => '/admin/delivery-addresses?contract=bravo',
        'contract area address' => '/admin/contracts/bravo/people/delivery-addresses',
    ]);

    it('is a 404 by old id, with no redirect that would reveal the slug', function () {
        foreach (["/admin/contracts/{$this->b->id}", "/admin/contracts/{$this->b->id}/hub", "/admin/delivery-addresses?contract={$this->b->id}", "/admin/contract-catalogue?contractId={$this->b->id}"] as $path) {
            $response = $this->get($path);

            $response->assertNotFound();
            expect($response->headers->get('Location'))->toBeNull();
        }
    });

    it('still opens its own contract by slug and by old id', function () {
        $this->get('/admin/contracts/alpha/overview')->assertOk();
        $this->get("/admin/contracts/{$this->a->id}/hub")->assertStatus(301)->assertRedirect('/admin/contracts/alpha/overview');
    });
});
