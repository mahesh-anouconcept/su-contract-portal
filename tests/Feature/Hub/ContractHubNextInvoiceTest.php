<?php

use App\ContractEngine\ContractVersions;
use App\Filament\Staff\Hub\OverviewCards;
use App\Filament\Staff\Pages\ContractHub;
use App\Models\Contract;
use App\Models\Invoice;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/*
 * Redesign R3c: the hub's "Next invoice" date (Figma 16:3) and the Preview portal button.
 */

beforeEach(function () {
    Notification::fake();
    Storage::fake('local');
    businessDetails();
    usePanel('lunar');
});

function hubOf(Contract $contract)
{
    return Livewire::test(ContractHub::class, ['contract' => $contract->slug]);
}

describe('next invoice', function () {
    it('counts the cycle from the last sent invoice, and from the live version before any is sent', function () {
        $w = invoiceWorld(14);
        $contract = $w['contract'];
        $cards = fn (): ?string => inContract($contract, fn () => app(OverviewCards::class)->nextInvoiceOn(14)?->format('Y-m-d'));
        $effective = inContract($contract, fn () => app(ContractVersions::class)->live()?->effective_from->timezone('Australia/Sydney')->addDays(14)->format('Y-m-d'));

        expect($cards())->toBe($effective);

        $sent = asStaffSend(draftFor($w));
        $issued = inContract($contract, fn () => Invoice::query()->findOrFail($sent->id)->issued_on->addDays(14)->format('Y-m-d'));

        expect($cards())->toBe($issued);
    });

    it('shows it on the billing card for an invoice holder, and reads this contract only (two-client)', function () {
        $b = invoiceWorld(14);
        asStaffSend(draftFor($b));
        $a = invoiceWorld(14);
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Invoice']));

        $sentB = inContract($b['contract'], fn () => Invoice::query()->where('status', 'sent')->firstOrFail()->issued_on);
        $html = hubOf($a['contract'])->assertSee('Next invoice')->html();

        expect($html)->not->toContain($sentB->addDays(14)->format('d/m/Y').'</dd>');
    });
});

describe('the Preview portal button', function () {
    it('shows for staff who may open the hub when the contract has an entry key, and not without one', function () {
        $w = invoiceWorld(14);
        signedIn(staffWith(['ViewAny:Contract']));
        $w['contract']->forceFill(['entry_key' => null])->save();

        hubOf($w['contract'])->assertDontSee('Preview portal');

        $w['contract']->forceFill(['entry_key' => str_repeat('k', 24)])->save();

        hubOf($w['contract'])->assertSee('Preview portal');
    });

    it('is not reachable by staff without permission to open the hub', function () {
        $w = invoiceWorld(14);
        $w['contract']->forceFill(['entry_key' => str_repeat('k', 24)])->save();
        signedIn(staffWith(['ViewAny:Invoice']));

        $this->get(ContractHub::getUrl(['contract' => $w['contract']->slug]))->assertForbidden();
    });
});
