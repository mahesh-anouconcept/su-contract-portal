<?php

use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Validation\ValidationException;

/*
 * CB1 C1: a draft may hold empty required fields. Each block says exactly what is missing, the
 * registry reports it, and a live contract refuses only what a save newly breaks.
 */

beforeEach(function () {
    $this->registry = app(BlockRegistry::class);
});

it('saves a client block with no contact and lists each missing field', function () {
    $block = $this->registry->find(ContractPartName::BasicInfo, 'client_details');
    $data = $block->validate(['client_name' => 'Bayside Schools']);

    expect($data['contact_name'] ?? null)->toBeNull()
        ->and($block->incompleteFields($data))->toHaveKeys(['abn', 'contact_name', 'contact_email'])
        ->and($block->incomplete($data))->toHaveCount(3)
        ->and($block->incomplete(clientDetails('Bayside Schools')))->toBe([]);
});

it('saves an invoice block with no recipient or terms, and refuses neither a zero nor a bad value', function () {
    $block = $this->registry->find(ContractPartName::Invoices, 'invoice_schedule');
    $data = $block->validate(['billing_cycle_days' => 30, 'recipient_name' => '', 'recipient_email' => '', 'payment_terms_days' => '']);

    expect($data['recipient_email'])->toBeNull()
        ->and($data['payment_terms_days'])->toBeNull()
        ->and(array_keys($block->incompleteFields($data)))->toBe(['recipient_email', 'payment_terms_days'])
        ->and($block->incompleteFields($block->validate(['billing_cycle_days' => 14, 'recipient_email' => 'ap@client.example', 'payment_terms_days' => '0'])))->toBe([]);

    expect(fn () => $block->validate(['billing_cycle_days' => 7]))->toThrow(ValidationException::class);
});

it('needs a help email or phone only when Southern Uniforms details are off', function () {
    $block = $this->registry->find(ContractPartName::BasicInfo, 'help_contact');

    expect($block->validate(['use_business_details' => true, 'note' => 'Ask the campus office first.']))
        ->toMatchArray(['use_business_details' => true, 'email' => null, 'note' => 'Ask the campus office first.'])
        ->and(fn () => $block->validate(['use_business_details' => false]))->toThrow(ContractRulesRefused::class);
});

it('reads a help block without the switch as its own contact, and one with it on as no contact of its own', function () {
    $own = ContractSnapshot::make([...contractParts(), 'basic_info' => [['type' => 'help_contact', 'data' => ['email' => 'help@acme.example']]]]);
    $business = ContractSnapshot::make([...contractParts(), 'basic_info' => [['type' => 'help_contact', 'data' => ['email' => null, 'use_business_details' => true]]]]);

    expect(ContractSnapshot::helpContact($own))->toMatchArray(['email' => 'help@acme.example', 'use_business_details' => false])
        ->and(ContractSnapshot::helpContact($business))->toBeNull();
});

it('reports the exact missing fields for a part, and an empty part', function () {
    $blocks = [['type' => 'client_details', 'key' => 'k1', 'data' => ['client_name' => 'A']], ['type' => 'contract_dates', 'key' => 'k2', 'data' => ['ends_on' => null]]];

    expect($this->registry->missing(ContractPartName::BasicInfo, $blocks))->toBe(['Add the client’s ABN.', 'Add the main contact’s name.', 'Add the main contact’s email.'])
        ->and($this->registry->missing(ContractPartName::BasicInfo, []))->toBe([ContractPartName::BasicInfo->emptyReason()]);
});

describe('a live contract', function () {
    beforeEach(function () {
        $this->contract = Contract::factory()->create();
        app(ContractContext::class)->set($this->contract);
        $this->by = builderStaff();
        publishContractVersion();
        $this->contract->refresh();
    });

    it('refuses a save that newly breaks a required field', function () {
        expect($this->contract->status)->toBe(ContractStatus::Live);

        $invoice = ['billing_cycle_days' => 30, 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@client.example', 'payment_terms_days' => null];

        expect(fn () => saveBuilderPart('invoices', [['type' => 'invoice_schedule', 'data' => $invoice]], $this->by))
            ->toThrow(ContractRulesRefused::class, 'payment terms');
    });

    it('still saves an unrelated change in a part that was already incomplete', function () {
        // Frozen below the editor: the part was incomplete before this save (a multiset, not "any reason").
        $part = ContractPart::query()->where('part', 'basic_info')->firstOrFail();
        DB::table('contract_parts')->where('id', $part->id)->update(['blocks' => json_encode([
            ['type' => 'client_details', 'key' => $part->blocks[0]['key'], 'data' => ['client_name' => 'Alpha']],
            ['type' => 'contract_dates', 'key' => $part->blocks[1]['key'], 'data' => ['ends_on' => null]],
        ])]);

        $saved = saveBuilderPart('basic_info', [
            ['type' => 'client_details', 'key' => $part->blocks[0]['key'], 'data' => ['client_name' => 'Alpha Renamed']],
            ['type' => 'contract_dates', 'key' => $part->blocks[1]['key'], 'data' => ['ends_on' => null]],
        ], $this->by);

        expect($saved->blocks[0]['data']['client_name'])->toBe('Alpha Renamed');
    });
});

it('checks the ABN: spaces are allowed, 11 digits, and the ATO checksum', function () {
    $block = $this->registry->find(ContractPartName::BasicInfo, 'client_details');

    expect($block->validate(['client_name' => 'A', 'abn' => '51 824 753 556'])['abn'])->toBe('51 824 753 556')
        ->and(fn () => $block->validate(['client_name' => 'A', 'abn' => '12 345 678 90']))->toThrow(ValidationException::class, 'An ABN has 11 digits. You typed 10.')
        ->and(fn () => $block->validate(['client_name' => 'A', 'abn' => '12 345 678 901']))->toThrow(ValidationException::class, 'does not pass the check');
});
