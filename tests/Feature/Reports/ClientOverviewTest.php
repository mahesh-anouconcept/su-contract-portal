<?php

use App\Auth\ClientPermissions as P;
use App\Filament\Client\Pages\ClientOverview;
use App\Orders\OrderPayments;
use App\Reports\ClientFigures;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * Task 11B: the client overview. Everybody active sees their own open orders and allowance; admins also see
 * what their role holds, for the people they may see and nobody else.
 */

beforeEach(function () {
    $this->w = shopWorld(approvals: ['mode' => 'client_admin'], legacy: true);
    giveAddress($this->w['west']);
    usePanel('portal');
    grantClientPermissions($this->w['branchAdminRole'], [P::VIEW_REPORTS, P::VIEW_ALLOWANCES]);
    $this->eastFunded = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['tops'], 2);   // employer $22.00, waits for the client admin
    $this->west = placeShopOrder($this->w['westUser'], $this->w['westUser'], $this->w['tops'], 1);         // employer $11.00
    forceState($this->eastFunded->order_id, 'approved');
    forceState($this->west->order_id, 'approved');
    $this->waiting = placeShopOrder($this->w['eastUser'], $this->w['eastUser'], $this->w['cap'], 1);       // card $5.50, state: waiting
    app(OrderPayments::class)->received($this->waiting->order_id); // paid: now waits for the client admin
    $this->theirs = shopWorld();
    placeShopOrder($this->theirs['eastUser'], $this->theirs['eastUser'], $this->theirs['tops'], 1);
    app(ContractContext::class)->set($this->w['contract']);
});

describe('who sees it', function () {
    it('opens for every active member and is refused to a deactivated one', function () {
        foreach (['eastUser', 'westAdmin', 'owner'] as $who) {
            actAs($this->w[$who]);
            Livewire::test(ClientOverview::class)->assertOk()->assertSee('Your open orders');
        }

        DB::table('contract_user')->where('id', $this->w['westUser']->id)->update(['deactivated_at' => now()]);
        actAs($this->w['westUser']);
        Livewire::test(ClientOverview::class)->assertForbidden();
        expect(app(ClientFigures::class)->for($this->w['westUser']->fresh()))->toBe(['tiles' => [], 'sections' => []]);
    });

    it('is not reachable by staff, and not by a signed-out visitor', function () {
        auth('web')->logout();
        $this->get('/overview')->assertRedirect();
        signedIn(superAdmin());
        expect($this->get('/overview')->status())->not->toBe(200);
    });
});

describe('what each person sees', function () {
    it('shows a plain user only their own open orders and allowance, with no admin tiles', function () {
        actAs($this->w['eastUser']);
        $figures = app(ClientFigures::class)->for($this->w['eastUser']);

        expect(array_column($figures['tiles'], 0))->toBe(['Your open orders'])
            ->and($figures['sections'][0]['lines'])->toHaveCount(2)
            ->and(array_column($figures['sections'][0]['lines'], 0))->toContain('#'.$this->waiting->order_id)->not->toContain('#'.$this->west->order_id);

        Livewire::test(ClientOverview::class)->assertSee('Tops')->assertDontSee('Employer paid this year')->assertDontSee('waiting for your approval');
    });

    it('shows a branch admin their branch’s spend to the cent, and not the other branch’s', function () {
        actAs($this->w['eastAdmin']);
        $tiles = collect(app(ClientFigures::class)->for($this->w['eastAdmin'])['tiles'])->mapWithKeys(fn (array $tile) => [$tile[0] => $tile[1]]);

        expect($tiles['Employer paid this year'])->toBe('$22.00')->and($tiles['Paid by card this year'])->toBe('$0.00')
            ->and($tiles)->not->toHaveKey('Orders waiting for your approval') // only the main admin decides the client step
            ->and($tiles['People in your team with an allowance'])->toBe('1')->and($tiles['Team allowance units left'])->toBe('0');
    });

    it('leaves deactivated people out of the team allowance', function () {
        DB::table('contract_user')->where('id', $this->w['eastUser']->id)->update(['deactivated_at' => now()]);
        actAs($this->w['eastAdmin']);
        $tiles = collect(app(ClientFigures::class)->for($this->w['eastAdmin']->fresh())['tiles'])->mapWithKeys(fn (array $tile) => [$tile[0] => $tile[1]]);

        expect($tiles['People in your team with an allowance'])->toBe('0')->and($tiles['Team allowance units left'])->toBe('0');
    });

    it('shows the main admin the whole contract’s spend, and never another contract’s', function () {
        actAs($this->w['owner']);
        $tiles = collect(app(ClientFigures::class)->for($this->w['owner'])['tiles'])->mapWithKeys(fn (array $tile) => [$tile[0] => $tile[1]]);

        expect($tiles['Employer paid this year'])->toBe('$33.00')->and($tiles['Paid by card this year'])->toBe('$0.00')
            ->and($tiles)->toHaveKey('Orders waiting for your approval');
        Livewire::test(ClientOverview::class)->assertSee('$33.00')->assertDontSee('$44.00');
    });

    it('shows an admin who may not approve, see reports or allowances only the tiles their role holds', function () {
        $this->w['branchAdminRole']->forceFill(['permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE]])->save();
        actAs($this->w['eastAdmin']);

        expect(array_column(app(ClientFigures::class)->for($this->w['eastAdmin'])['tiles'], 0))->toBe(['Your open orders']);
    });

    it('never lists another person’s orders as the viewer’s own', function () {
        actAs($this->w['westAdmin']);
        $lines = app(ClientFigures::class)->for($this->w['westAdmin'])['sections'][0]['lines'];

        expect($lines)->toBe([]);
    });
});

describe('speed', function () {
    it('stays within a small query budget for the main admin', function () {
        actAs($this->w['owner']);
        DB::enableQueryLog();
        Livewire::test(ClientOverview::class);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect($count)->toBeLessThan(60);
    });
});
