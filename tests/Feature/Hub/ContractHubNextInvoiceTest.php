<?php

use App\Filament\Staff\Hub\OverviewCards;
use App\Filament\Staff\Pages\ContractHub;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\StaffContractPin;
use Carbon\CarbonImmutable;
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
    it('is the day a delivered order’s cycle ends, today once that day has passed, and nothing once all is billed', function () {
        $w = invoiceWorld(14);
        setLine(lineIdOf($w['orderId']), ['shipped' => 1]);
        $contract = $w['contract'];
        $next = fn (): ?string => inContract($contract, fn () => app(OverviewCards::class)->nextInvoiceOn()?->format('Y-m-d'));

        $this->travelTo(CarbonImmutable::parse('2027-03-05 09:00', 'Australia/Sydney'));
        expect($next())->toBe('2027-03-15');

        $this->travelTo(CarbonImmutable::parse('2027-03-20 09:00', 'Australia/Sydney'));
        expect($next())->toBe('2027-03-20');

        asStaffSend(draftFor($w));
        expect($next())->toBeNull();
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Invoice']));
        hubOf($contract)->assertSee('Nothing delivered to bill yet');
    });

    it('shows it on the billing card for an invoice holder, and reads this contract only (two-client)', function () {
        // B has a shipped, unbilled order due 15/03/2027; A has nothing to bill yet.
        $b = invoiceWorld(14);
        setLine(lineIdOf($b['orderId']), ['shipped' => 1]);
        $a = invoiceWorld(14);
        $this->travelTo(CarbonImmutable::parse('2027-03-05 09:00', 'Australia/Sydney'));
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:Invoice']));

        hubOf($a['contract'])->assertSee('Next invoice')->assertSee('Nothing delivered to bill yet')->assertDontSee('15/03/2027');
        hubOf($b['contract'])->assertSee('15/03/2027');
    });
});

describe('the Preview portal button', function () {
    it('always shows for staff who may open the hub, and opens the Branding tab when the contract has no entry key', function () {
        $w = invoiceWorld(14);
        signedIn(staffWith(['ViewAny:Contract']));
        $w['contract']->forceFill(['entry_key' => null])->save();

        hubOf($w['contract'])->assertSee('Preview portal')->assertSee('tab=branding', false);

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

describe('the Pin action in the More menu', function () {
    it('pins and unpins the contract for the signed-in staff member only', function () {
        $w = invoiceWorld(14);
        $staff = signedIn(staffWith(['ViewAny:Contract']));
        $pinned = fn (): bool => StaffContractPin::query()->where('contract_id', $w['contract']->id)->exists();

        hubOf($w['contract'])->callAction('togglePin');
        expect($pinned())->toBeTrue()
            ->and(StaffContractPin::query()->where('contract_id', $w['contract']->id)->value('staff_id'))->toBe($staff->id);

        hubOf($w['contract'])->callAction('togglePin');
        expect($pinned())->toBeFalse();
    });
});
