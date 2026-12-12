<?php

use App\Auth\ClientInvitations;
use App\Filament\Staff\Pages\ContractHub;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractVersion;
use Filament\Facades\Filament;
use Livewire\Livewire;

const ROLLBACK_PERMISSIONS = ['ViewAny:Contract', 'ViewAny:ContractVersion', 'RollBack:Contract', 'Publish:Contract'];

function historyHub(Contract $contract)
{
    return Livewire::withQueryParams(['tab' => 'history'])->test(ContractHub::class, ['contract' => $contract->slug]);
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('lunar'));
    $this->a = Contract::factory()->create(['name' => 'Alpha']);
    $this->b = Contract::factory()->create(['name' => 'Bravo']);
    [$this->a1, $this->a2] = inContract($this->a, fn () => [publishContractVersion(), publishContractVersion()]);
    $this->b1 = inContract($this->b, fn () => publishContractVersion());
});

describe('roll back from the History tab', function () {
    it('shows the button on past versions only, to staff who may roll back', function () {
        signedIn(staffWith(ROLLBACK_PERMISSIONS));

        historyHub($this->a)->assertSeeHtml("roll-back-{$this->a1->number}")->assertDontSeeHtml("roll-back-{$this->a2->number}");

        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:ContractVersion']));
        historyHub($this->a)->assertDontSeeHtml('roll-back-');

        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:ContractVersion', 'RollBack:Contract']));
        historyHub($this->a)->assertDontSeeHtml('roll-back-');
    });

    it('publishes a copy as a new version, keeps history, and records the reason in the audit', function () {
        signedIn(staffWith(ROLLBACK_PERMISSIONS));

        historyHub($this->a)
            ->callAction('rollBackVersion', ['reason' => 'Wrong prices went live'], ['version' => $this->a1->id])
            ->assertNotified('Rolled back: a new version is live from today');

        $versions = inContract($this->a, fn () => ContractVersion::query()->orderBy('number')->get());
        expect($versions)->toHaveCount(3)
            ->and($versions[2]->snapshot)->toEqual($this->a1->snapshot)
            ->and($versions[0]->snapshot)->toEqual($this->a1->snapshot);

        $audit = Audit::query()->where('event', 'rolled_back')->latest('id')->firstOrFail();
        expect($audit->new_values)->toMatchArray(['copied_from_version' => $this->a1->number, 'reason' => 'Wrong prices went live']);
    });

    it('needs a reason', function () {
        signedIn(staffWith(ROLLBACK_PERMISSIONS));

        historyHub($this->a)->callAction('rollBackVersion', ['reason' => ''], ['version' => $this->a1->id])->assertHasActionErrors(['reason' => 'required']);
        expect(inContract($this->a, fn () => ContractVersion::query()->count()))->toBe(2);
    });

    it('is refused without the permission', function () {
        signedIn(staffWith(['ViewAny:Contract', 'ViewAny:ContractVersion']));

        historyHub($this->a)->assertActionHidden('rollBackVersion', ['version' => $this->a1->id]);
        expect(inContract($this->a, fn () => ContractVersion::query()->count()))->toBe(2);
    });

    it('finds nothing for another contract’s version, by id, and the hub slug of another contract is a 404', function () {
        signedIn(staffWith(ROLLBACK_PERMISSIONS));

        historyHub($this->a)->call('mountAction', 'rollBackVersion', ['version' => $this->b1->id])->assertNotFound();
        expect(inContract($this->a, fn () => ContractVersion::query()->count()))->toBe(2)
            ->and(inContract($this->b, fn () => ContractVersion::query()->count()))->toBe(1);

        $staff = staffWith(ROLLBACK_PERMISSIONS);
        signedIn($staff);
        $this->get('/admin/contracts/no-such-contract?tab=history')->assertNotFound();
    });

    it('keeps a published contract sending invitations at once after a roll back', function () {
        signedIn(staffWith(ROLLBACK_PERMISSIONS));
        $before = inContract($this->a, fn () => app(ClientInvitations::class)->holdsInvitations());

        historyHub($this->a)->callAction('rollBackVersion', ['reason' => 'Back to start'], ['version' => $this->a1->id]);

        expect(inContract($this->a, fn () => app(ClientInvitations::class)->holdsInvitations()))->toBe($before);
    });
});
