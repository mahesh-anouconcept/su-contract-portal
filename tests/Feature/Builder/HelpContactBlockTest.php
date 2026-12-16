<?php

use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\Enums\ContractPartName;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Validation\ValidationException;

/*
 * B4a decision 8: help_contact is a small optional builder block. What it saves is what the shop
 * footer reads, and it stays optional.
 */

beforeEach(function () {
    $this->block = app(BlockRegistry::class)->find(ContractPartName::BasicInfo, 'help_contact');
});

it('keeps a clean contact and fills the unused keys with null', function () {
    expect($this->block->validate(['email' => ' help@acme.example ', 'phone' => '1300 123 456', 'hours' => '', 'note' => 'Ask for Jo.']))
        ->toBe(['email' => 'help@acme.example', 'phone' => '1300 123 456', 'hours' => null, 'note' => 'Ask for Jo.', 'use_business_details' => false])
        ->and($this->block->validate(['phone' => '(02) 9000 1234']))->toBe(['email' => null, 'phone' => '(02) 9000 1234', 'hours' => null, 'note' => null, 'use_business_details' => false]);
});

it('refuses a contact that is not real, or that has no way to reach anyone', function () {
    foreach ([['email' => 'not-an-email'], ['phone' => 'call me maybe'], ['email' => 'a@b.example', 'note' => str_repeat('x', 301)], ['email' => str_repeat('a', 121).'@b.example']] as $bad) {
        expect(fn () => $this->block->validate($bad))->toThrow(ValidationException::class);
    }

    expect(fn () => $this->block->validate(['hours' => 'Mon to Fri', 'note' => 'Ring us']))->toThrow(ContractRulesRefused::class, 'email address or a phone number');
});

it('is optional: a contract publishes without it, and with it the shop reads it from the version', function () {
    app(ContractContext::class)->set(Contract::factory()->create());
    $without = publishContractVersion();
    expect(ContractSnapshot::helpContact($without->snapshot))->toBeNull();

    $parts = ['basic_info' => [
        ['type' => 'client_details', 'data' => clientDetails('Harbour Hotels')],
        ['type' => 'contract_dates', 'data' => ['ends_on' => null]],
        ['type' => 'help_contact', 'data' => ['email' => 'help@acme.example', 'phone' => '', 'hours' => 'Mon to Fri, 9 to 5']],
    ]];
    publishContractVersion($parts);

    expect(ContractSnapshot::helpContact(app(ContractVersions::class)->live()->snapshot))
        ->toEqual(['email' => 'help@acme.example', 'phone' => null, 'hours' => 'Mon to Fri, 9 to 5', 'note' => null, 'use_business_details' => false]);
});
