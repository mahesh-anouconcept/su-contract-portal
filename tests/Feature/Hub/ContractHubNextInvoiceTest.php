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
