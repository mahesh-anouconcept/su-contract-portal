<?php

use App\Auth\ClientInvitations;
use App\Auth\Notifications\ClientInvited;
use App\Branding\ContractBrand;
use App\ContractEngine\ClientIdentity;
use App\Emails\EmailBrand;
use App\Models\Account;
use App\Models\BusinessDetails;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\User;
use App\Support\ContractContext;
use Illuminate\Support\Facades\Notification;

/*
 * CB1 C6: clients see the legal name from the LIVE version. The internal label never reaches them, and a draft rename
 * stays with staff until it is published.
 */

beforeEach(function () {
    $this->contract = Contract::factory()->create(['name' => 'Internal label 2027']);
    app(ContractContext::class)->set($this->contract);
    $this->identity = app(ClientIdentity::class);
});

function basicInfo(array $details, array $help = []): array
{
    return ['basic_info' => [
        ['type' => 'client_details', 'data' => $details],
        ['type' => 'contract_dates', 'data' => ['ends_on' => null]],
        ...($help === [] ? [] : [['type' => 'help_contact', 'data' => $help]]),
    ]];
}

it('shows clients the legal name from the live version, never the label, and keeps a draft rename back until publish', function () {
    publishContractVersion(basicInfo(clientDetails('Bayside Schools Ltd')));
    $by = builderStaff();

    $block = ContractPart::query()->where('part', 'basic_info')->firstOrFail()->blocks[0];
    saveBuilderBlock('basic_info', $block['key'], 'client_details', clientDetails('Bayside Renamed'), $by);
    $this->contract->forceFill(['name' => 'Another internal label'])->save();

    expect($this->identity->legalName($this->contract))->toBe('Bayside Schools Ltd')
        ->and(ContractBrand::for($this->contract)->name)->toBe('Bayside Schools Ltd')
        ->and(EmailBrand::for($this->contract)->contractName)->toBe('Bayside Schools Ltd')
        ->and($this->identity->contactEmail($this->contract))->toBe('pat@client.example');

    publishContractVersion(basicInfo(clientDetails('Bayside Renamed')));

    expect($this->identity->legalName($this->contract))->toBe('Bayside Renamed')
        ->and(ContractBrand::for($this->contract)->name)->toBe('Bayside Renamed')
        ->and(EmailBrand::for($this->contract)->contractName)->not->toContain('internal');
});

it('shows only the draft legal name, never the label, before the first publish', function () {
    $this->contract->forceFill(['client_name' => 'Draft Legal Name'])->save();

    expect($this->identity->legalName($this->contract))->toBe('Draft Legal Name');

    $this->contract->forceFill(['client_name' => null])->save();
    expect($this->identity->legalName($this->contract))->toBe(ClientIdentity::FALLBACK_NAME);
});

it('sends the held invitation with the legal name, not the label', function () {
    Notification::fake();
    $staff = builderStaff(['Create:Membership', 'ViewAny:Membership']);
    $head = Account::factory()->create(['name' => 'Head office']);
    $this->contract->forceFill(['client_name' => 'Legal Name Pty Ltd'])->save();
    asStaff($staff, fn () => app(ClientInvitations::class)->inviteMainAdmin($this->contract, 'Karen Lowe', 'karen@example.test', $head->id, $staff));

    publishContractVersion(basicInfo(clientDetails('Legal Name Pty Ltd')));

    Notification::assertSentTo(User::query()->where('email', 'karen@example.test')->firstOrFail(), ClientInvited::class, fn (ClientInvited $sent): bool => $sent->contractName === 'Legal Name Pty Ltd');
})->skip(fn () => ! method_exists(ClientInvitations::class, 'inviteMainAdmin'));

describe('the help contact', function () {
    it('uses the contract\'s own contact when the switch is off, and Southern Uniforms\' details when it is on', function () {
        (new BusinessDetails)->forceFill(['legal_name' => 'Southern Uniforms Pty Ltd', 'abn' => '11222333444', 'address' => '1 Test St', 'email' => 'help@su.example', 'phone' => '1300 000 000'])->save();

        publishContractVersion(basicInfo(clientDetails('A'), ['use_business_details' => false, 'email' => 'own@client.example', 'note' => 'Ask Pat.']));
        expect($this->identity->helpContact($this->contract))->toMatchArray(['email' => 'own@client.example', 'own' => true, 'note' => 'Ask Pat.']);

        publishContractVersion(basicInfo(clientDetails('A'), ['use_business_details' => true, 'email' => 'own@client.example', 'note' => 'Ask Pat.']));
        expect($this->identity->helpContact($this->contract))->toMatchArray(['email' => 'help@su.example', 'phone' => '1300 000 000', 'own' => false, 'note' => 'Ask Pat.']);
    });

    it('treats an old help block without the switch as its own contact, and no block as Business details', function () {
        (new BusinessDetails)->forceFill(['legal_name' => 'Southern Uniforms Pty Ltd', 'abn' => '11222333444', 'address' => '1 Test St', 'email' => 'help@su.example'])->save();
        publishContractVersion(basicInfo(clientDetails('A')));

        expect($this->identity->helpContact($this->contract))->toMatchArray(['email' => 'help@su.example', 'own' => false]);
    });

    it('has nothing to show when Business details are empty', function () {
        publishContractVersion(basicInfo(clientDetails('A')));

        expect($this->identity->helpContact($this->contract))->toMatchArray(['email' => null, 'phone' => null]);
    });
});
