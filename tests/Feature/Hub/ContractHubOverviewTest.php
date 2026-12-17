<?php

use App\ContractEngine\ContractSetupProgress;
use App\Filament\Staff\Pages\ContractHub;
use App\Models\Account;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 * Redesign R3a: the Overview cards of the contract hub (Figma 16:3). Each card asks for the permission of the
 * page it links to and reads one contract only. Contract A holds one order (2 tops by allowance, 1 by card).
 */

beforeEach(function () {
    Cache::flush();
    $this->w = deskWorlds();
    $this->a = $this->w['a']['contract'];
    $this->b = $this->w['b']['contract'];
    usePanel('lunar');
});

function overview(Contract $contract)
{
    return Livewire::test(ContractHub::class, ['contract' => $contract->slug]);
}

describe('the key figures', function () {
    it('shows spend, orders and allowance for a person who may see reports, and no invoice figure without invoices', function () {
        forceState($this->w['orderA'], 'approved');
        signedIn(staffWith(['ViewAny:Contract', 'View:Reports']));

        overview($this->a)->assertSee('Spend, 30 days')->assertSee('Orders, 30 days')->assertSee('Allowance used this year')
            ->assertDontSee('Owed on open invoices')->assertSeeHtml('data-kpi="spend"');
    });

    it('hides the report figures from a person without the reports permission, and shows owed to invoice holders', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Invoice']));

        overview($this->a)->assertDontSee('Spend, 30 days')->assertDontSee('Allowance used this year')->assertSee('Owed on open invoices')->assertSee('Nothing owed');
    });

    it('counts this contract’s spend only, in whole cents (two-client)', function () {
        forceState($this->w['orderA'], 'approved');
        forceState($this->w['orderB'], 'approved');
        signedIn(superAdmin());

        $a = overview($this->a)->html();
        $b = overview($this->b)->html();

        expect($a)->toContain('data-kpi="orders"')->and($b)->toContain('data-kpi="orders"');
        $figures = fn (string $html): array => [preg_match('/data-kpi="spend".*?(\$[\d,]+\.\d\d)/s', $html, $m) ? $m[1] : null, preg_match('/data-kpi="orders".*?tabular-nums[^>]*>\s*(\d+)/s', $html, $n) ? $n[1] : null];
        expect($figures($a)[1])->toBe('1')->and($figures($b)[1])->toBe('1');
    });

    it('says "No allowance" when the live version has no allowance block', function () {
        signedIn(superAdmin());
        $bare = Contract::factory()->create(['name' => 'Bare']);

        overview($bare)->assertSee('No allowance');
    });
});

describe('recent orders', function () {
    it('lists this contract’s orders for an orders-desk holder, linked to the inbox filtered to the contract', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:OrderDetail']));

        $html = overview($this->a)->assertSee('Recent orders')->assertSee('#'.$this->w['orderA'])->assertSee('All 1 order')->html();

        expect(urldecode($html))->toContain('/admin/order-desk?tableFilters[contract][value]='.$this->a->id);
    });

    it('never shows another contract’s order (two-client)', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:OrderDetail']));

        overview($this->a)->assertDontSeeHtml('data-order="#'.$this->w['orderB'].'"');
        overview($this->b)->assertSeeHtml('data-order="#'.$this->w['orderB'].'"')->assertDontSeeHtml('data-order="#'.$this->w['orderA'].'"');
    });

    it('is not shown without the orders permission', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        overview($this->a)->assertDontSee('Recent orders');
    });
});

describe('needs attention: orders waiting for approval', function () {
    it('shows a Review row to a person who may approve, counting this contract only', function () {
        signedIn(staffWith(['ViewAny:Contract', 'Approve:Order']));

        overview($this->a)->assertSee('1 order is waiting for approval')->assertSee('Review');
    });

    it('does not show the row without the approval permission', function () {
        signedIn(staffWith(['ViewAny:Contract']));

        overview($this->a)->assertDontSee('waiting for approval');
    });
});

describe('how this contract works and billing', function () {
    it('writes the live version’s rules as plain sentences and links Edit to the builder', function () {
        inContract($this->a, fn () => publishContractVersion([...orderRuleParts(['payer_model' => 'allowance', 'card_extras_allowed' => true], ['mode' => 'su']),
            'invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 30, 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@client.test', 'payment_terms_days' => 14]]]], legacy: true));
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Invoice', 'Update:Contract']));

        overview($this->a)->assertSee('How this contract works')->assertSee('The company pays up to each person’s limit.')
            ->assertSee('Southern Uniforms approves every order.')->assertSee('invoiced every 30 days after delivery')
            ->assertSee('Billing')->assertSee('ap@client.test')->assertSee('14 days')->assertSee('Every 30 days after delivery');
    });

    it('shows the billing card only to invoice holders', function () {
        inContract($this->a, fn () => publishContractVersion([...orderRuleParts(),
            'invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 14, 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@client.test', 'payment_terms_days' => 7]]]], legacy: true));
        signedIn(staffWith(['ViewAny:Contract']));

        overview($this->a)->assertSee('How this contract works')->assertDontSee('ap@client.test')->assertDontSeeHtml('data-test="hub-billing"');
    });

    it('reads each contract’s own version (two-client)', function () {
        inContract($this->b, fn () => publishContractVersion([...orderRuleParts(),
            'invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 14, 'recipient_name' => 'B', 'recipient_email' => 'b-only@client.test', 'payment_terms_days' => 7]]]], legacy: true));
        app(ContractContext::class)->clear();
        signedIn(superAdmin());

        overview($this->a)->assertDontSee('b-only@client.test');
        overview($this->b)->assertSee('b-only@client.test');
    });
});

describe('the set-up card', function () {
    it('is open while set-up is incomplete', function () {
        signedIn(superAdmin());

        overview($this->a)->assertSeeHtml('x-data="{ open: true }"')->assertDontSee('>View<', false);
    });

    it('collapses to one card with a View link once complete', function () {
        $this->a->forceFill(['brand_primary' => '#242256', 'client_name' => 'Alpha Pty Ltd'])->save();
        inContract($this->a, fn () => Account::query()->orderBy('id')->firstOrFail()->forceFill(['address_recipient' => 'Dock', 'address_line_one' => '1 Main St', 'address_suburb' => 'Sydney', 'address_state' => 'NSW', 'address_postcode' => '2000'])->save());
        $progress = inContract($this->a, fn () => app(ContractSetupProgress::class)->forCurrentContract());
        expect(collect($progress['steps'])->where('done', false)->pluck('key')->all())->toBe([], 'the order world is a finished set-up');
        signedIn(superAdmin());

        overview($this->a)->assertSeeHtml('x-data="{ open: false }"')->assertSee('Set-up complete')->assertSee('7 of 7 tasks')->assertSee('View');
    });
});

describe('the top bar trail', function () {
    it('reads "Contracts" then the contract name, and 404s for a contract the person may not see', function () {
        signedIn(limitedStaff(['ViewAny:Contract'], [$this->a]));

        expect(ContractHub::trail((string) $this->a->id))->toMatchArray(['label' => 'Contracts', 'current' => $this->a->name])
            ->and(ContractHub::trail((string) $this->b->id))->toBeNull()
            ->and(ContractHub::trail('abc'))->toBeNull();
    });
});
