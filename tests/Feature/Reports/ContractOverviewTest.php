<?php

use App\Filament\Staff\Pages\ContractOverview;
use App\Reports\ContractFigures;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

/*
 * Task 11B: the staff contract overview. One contract at a time, chosen with ?contract= and checked on
 * every request, so a hidden contract is simply not found.
 */

beforeEach(function () {
    $this->w = reportWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    app(ContractContext::class)->set($this->a);
    $cap = placeShopOrder($this->w['a']['eastUser'], $this->w['a']['eastUser'], $this->w['a']['cap'], 1); // 1 cap, $5.50 by card
    forceState($cap->order_id, 'approved');
    app(ContractContext::class)->clear();
    usePanel('lunar');
});

describe('who may open it (both directions)', function () {
    it('opens for a holder of View:Reports and for a super admin', function () {
        foreach ([limitedStaff(['View:Reports'], [$this->a]), superAdmin()] as $holder) {
            $this->flushSession();
            signedIn($holder);
            $this->get("/admin/contract-overview?contract={$this->a->slug}")->assertOk();
        }
    });

    it('is refused to every other role, to the same permission without an authenticator app, and to a client user', function () {
        foreach ([
            staffMember(mfa: false, roles: [roleWith(['View:Reports'])->name]),
            staffWith(['Export:Reports', 'ViewAny:Audit', 'ViewAny:OrderDetail']),
            staffMember(),
        ] as $refused) {
            $this->flushSession();
            signedIn($refused);
            expect($this->get("/admin/contract-overview?contract={$this->a->slug}")->status())->not->toBe(200);
        }

        $this->flushSession();
        actAs($this->w['a']['owner']);
        expect($this->get("/admin/contract-overview?contract={$this->a->slug}")->status())->not->toBe(200);
    });
});

describe('the figures, to the cent', function () {
    it('shows contract A’s own money, items and branches, and none of contract B’s', function () {
        signedIn(superAdmin());

        Livewire::withQueryParams(['contract' => $this->a->slug])->test(ContractOverview::class)
            ->assertSee('$33.00')->assertSee('$16.50')   // employer and card this month
            ->assertSee('Polo shirt')->assertSee('East')->assertSee('West')
            ->assertSee($this->a->name)->assertDontSee($this->b->name);
    });

    it('works the contract’s money out with the spend rule: month and year, employer against card', function () {
        app(ContractContext::class)->set($this->a);
        $figures = app(ContractFigures::class)->forCurrentContract();

        expect($figures['month'])->toBe(['orders' => 4, 'employer' => '$33.00', 'card' => '$16.50'])
            ->and($figures['year'])->toBe(['orders' => 4, 'employer' => '$33.00', 'card' => '$16.50'])
            ->and($figures['items'][0])->toBe(['Polo shirt', '4'])
            ->and(array_column($figures['items'], 0))->toContain('Cap')
            ->and($figures['branches'])->toBe([['East', '3', '$38.50'], ['West', '1', '$11.00']]);

        app(ContractContext::class)->set($this->b);
        $other = app(ContractFigures::class)->forCurrentContract();
        expect($other['year'])->toBe(['orders' => 1, 'employer' => '$11.00', 'card' => '$0.00']);
    });

    it('puts an order in the month it was placed, by Sydney time', function () {
        $last = $this->w['a']['west']->order_id;
        DB::table('order_details')->where('order_id', $last)->update(['created_at' => now('Australia/Sydney')->startOfYear()->subHour()->utc()]);
        app(ContractContext::class)->set($this->a);
        $figures = app(ContractFigures::class)->forCurrentContract();

        expect($figures['year']['orders'])->toBe(3)->and($figures['year']['employer'])->toBe('$22.00');
    });
});

describe('limited staff and two clients', function () {
    it('shows a limited person their contract, and 404s contract B by id', function () {
        signedIn(limitedStaff(['View:Reports'], [$this->a]));

        $this->get("/admin/contract-overview?contract={$this->a->slug}")->assertOk()->assertSee($this->a->name);
        $this->get("/admin/contract-overview?contract={$this->b->slug}")->assertOk()->assertDontSee($this->b->name)->assertSee('Choose a contract to start');
        Livewire::withQueryParams(['contract' => $this->a->slug])->test(ContractOverview::class)->mountAction('chooseContract')->assertSee($this->a->name)->assertDontSee($this->b->name);
    });

    it('can’t be pointed at another contract with a crafted property', function () {
        signedIn(limitedStaff(['View:Reports'], [$this->a]));
        $page = Livewire::withQueryParams(['contract' => $this->a->slug])->test(ContractOverview::class);

        expect(fn () => $page->set('contractId', $this->b->id))->toThrow(CannotUpdateLockedPropertyException::class);
    });

    it('ends the page when access is taken away mid-session', function () {
        $staff = limitedStaff(['View:Reports'], [$this->a]);
        signedIn($staff);
        $page = Livewire::withQueryParams(['contract' => $this->a->slug])->test(ContractOverview::class);
        DB::table('staff_contract_access')->where('staff_id', $staff->id)->delete();
        signedIn($staff->fresh());

        $page->call('$refresh')->assertNotFound();
    });
});

describe('speed', function () {
    it('stays within a small query budget', function () {
        signedIn(superAdmin());
        DB::enableQueryLog();
        Livewire::withQueryParams(['contract' => $this->a->slug])->test(ContractOverview::class);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($count)->toBeLessThan(60);
    });
});
