<?php

use App\ContractEngine\ContractBlockChanged;
use App\ContractEngine\ContractGroups;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractGroup;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/*
 * CB1 C2: the editor saves one block at a time. A server-side token per block stops two people
 * overwriting each other, and nothing here lets one contract's save reach another's.
 */

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->a);
    $this->by = builderStaff();
    $this->parts = app(ContractParts::class);
});

describe('saving a block', function () {
    it('creates a singleton block, returns the key and token read back from the row, and saves again without a false conflict', function () {
        $first = saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Bayside Schools'], $this->by);

        expect($first['key'])->toBeString()->not->toBe('')
            ->and($first['token'])->toBe($this->parts->blockToken(ContractPartName::BasicInfo, $first['key'], 'client_details'))
            ->and(ContractPart::query()->sole()->blocks[0]['data']['client_name'])->toBe('Bayside Schools');

        $second = saveBuilderBlock('basic_info', $first['key'], 'client_details', ['client_name' => 'Bayside Schools Ltd', 'contact_name' => null, 'contact_email' => 'k@client.example'], $this->by, $first['token']);
        $third = saveBuilderBlock('basic_info', $second['key'], 'client_details', $second['data'], $this->by, $second['token']);

        expect($second['key'])->toBe($first['key'])->and($third['token'])->toBe($second['token']);
    });

    it('keeps nested lists and null values stable across saves', function () {
        $first = saveBuilderBlock('people_accounts', null, 'staff_details', ['departments' => ['Kitchen', 'Front of house'], 'job_titles' => [], 'employment_types' => []], $this->by);
        $again = saveBuilderBlock('people_accounts', $first['key'], 'staff_details', $first['data'], $this->by, $first['token']);

        expect($again['token'])->toBe($first['token']);
    });

    it('saves two different blocks of one part, each with its own token', function () {
        $client = saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Bayside'], $this->by);
        $help = saveBuilderBlock('basic_info', null, 'help_contact', ['use_business_details' => true], $this->by);
        $client2 = saveBuilderBlock('basic_info', $client['key'], 'client_details', ['client_name' => 'Bayside 2'], $this->by, $client['token']);

        expect(ContractPart::query()->sole()->blocks)->toHaveCount(2)
            ->and($help['key'])->not->toBe($client['key'])
            ->and($client2['data']['client_name'])->toBe('Bayside 2');
    });

    it('audits the change before and after, and writes no audit row when nothing changed', function () {
        $first = saveBuilderBlock('invoices', null, 'invoice_schedule', ['billing_cycle_days' => 30], $this->by);
        $changed = saveBuilderBlock('invoices', $first['key'], 'invoice_schedule', ['billing_cycle_days' => 14], $this->by, $first['token']);
        $count = Audit::query()->count();
        saveBuilderBlock('invoices', $changed['key'], 'invoice_schedule', $changed['data'], $this->by, $changed['token']);

        $updated = Audit::query()->where('event', 'updated')->sole();
        expect(json_decode($updated->old_values['blocks'], true)[0]['data']['billing_cycle_days'])->toBe(30)
            ->and(json_decode($updated->new_values['blocks'], true)[0]['data']['billing_cycle_days'])->toBe(14)
            ->and(Audit::query()->count())->toBe($count);
    });

    it('keeps the draft client name on the contract row for staff lists', function () {
        saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Bayside Schools'], $this->by);

        expect($this->a->fresh()->client_name)->toBe('Bayside Schools');
    });

    it('saves a draft block that still has empty required fields', function () {
        $saved = saveBuilderBlock('invoices', null, 'invoice_schedule', ['billing_cycle_days' => 30, 'recipient_email' => '', 'payment_terms_days' => ''], $this->by);

        expect($saved['data']['payment_terms_days'])->toBeNull();
    });
});

describe('two people at once', function () {
    it('refuses the second editor of the same block and says who saved last', function () {
        $loaded = saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Bayside'], $this->by);
        $other = builderStaff();
        saveBuilderBlock('basic_info', $loaded['key'], 'client_details', ['client_name' => 'Bayside Ltd'], $other, $loaded['token']);

        try {
            saveBuilderBlock('basic_info', $loaded['key'], 'client_details', ['client_name' => 'Bayside Pty'], $this->by, $loaded['token']);
            $this->fail('The stale save should be refused.');
        } catch (ContractBlockChanged $changed) {
            expect($changed)->toBeInstanceOf(ContractRulesRefused::class)
                ->and($changed->savedBy)->toBe($other->full_name)
                ->and($changed->savedAt)->not->toBeNull();
        }

        expect(ContractPart::query()->sole()->blocks[0]['data']['client_name'])->toBe('Bayside Ltd');
    });

    it('refuses a second creation of the same missing block', function () {
        $token = $this->parts->blockToken(ContractPartName::BasicInfo, null, 'help_contact');
        saveBuilderBlock('basic_info', null, 'help_contact', ['use_business_details' => true], builderStaff(), $token);

        expect(fn () => saveBuilderBlock('basic_info', null, 'help_contact', ['use_business_details' => true, 'note' => 'Mine'], $this->by, $token))->toThrow(ContractBlockChanged::class);
    });

    it('refuses a whole-part save from the old builder after a block autosave', function () {
        $loaded = $this->parts->token(ContractPartName::BasicInfo);
        saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Bayside'], $this->by);

        expect(fn () => asStaff($this->by, fn () => $this->parts->save(ContractPartName::BasicInfo, [['type' => 'client_details', 'data' => ['client_name' => 'Old']]], $this->by, $loaded)))->toThrow(ContractRulesRefused::class);
    });

    it('refuses a block that was removed since the screen loaded it', function () {
        $saved = saveBuilderBlock('basic_info', null, 'help_contact', ['use_business_details' => true], $this->by);
        ContractPart::query()->sole()->forceFill(['blocks' => [['type' => 'contract_dates', 'data' => ['ends_on' => null]]]])->save();

        expect(fn () => saveBuilderBlock('basic_info', $saved['key'], 'help_contact', ['use_business_details' => true], $this->by, $saved['token']))->toThrow(ContractBlockChanged::class);
    });
});

describe('refusals', function () {
    it('refuses invalid data, leaves the part as it was and names the block', function () {
        $saved = saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Bayside'], $this->by);

        expect(fn () => saveBuilderBlock('basic_info', $saved['key'], 'client_details', ['client_name' => ''], $this->by, $saved['token']))->toThrow(ValidationException::class)
            ->and(ContractPart::query()->sole()->blocks[0]['data']['client_name'])->toBe('Bayside');
    });

    it('refuses a help block that is switched off with no email or phone', function () {
        expect(fn () => saveBuilderBlock('basic_info', null, 'help_contact', ['use_business_details' => false], $this->by))->toThrow(ContractRulesRefused::class);
    });

    it('refuses staff without Update contracts, and writes nothing', function () {
        $viewOnly = staffWith(['ViewAny:Contract']);

        expect(fn () => saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'X'], $viewOnly))->toThrow(AuthorizationException::class)
            ->and(ContractPart::query()->count())->toBe(0);
    });

    it('refuses an unknown block type and an unknown key', function () {
        expect(fn () => saveBuilderBlock('basic_info', null, 'nonsense', [], $this->by))->toThrow(ContractRulesRefused::class)
            ->and(fn () => saveBuilderBlock('basic_info', '01JNOTAKEY00000000000000', 'client_details', ['client_name' => 'X'], $this->by, 'x'))->toThrow(ContractBlockChanged::class);
    });

    it('refuses an archived contract', function () {
        $this->a->forceFill(['status' => ContractStatus::Archived])->save();

        expect(fn () => saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'X'], $this->by))->toThrow(ContractRulesRefused::class, 'archived');
    });

    it('refuses limited staff who have no access to the contract', function () {
        $limited = builderStaff();
        $limited->forceFill(['contracts_limited' => true])->save();

        expect(fn () => saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'X'], $limited))->toThrow(AuthorizationException::class)
            ->and(ContractPart::query()->count())->toBe(0);
    });
});

describe('two clients', function () {
    it('refuses a Contract object that is not the open one', function () {
        expect(fn () => asStaff($this->by, fn () => $this->parts->saveBlock($this->b, ContractPartName::BasicInfo, null, 'client_details', ['client_name' => 'X'], $this->by, 'x')))->toThrow(ContractRulesRefused::class);
    });

    it('never lets a save in contract A change contract B, and refuses A\'s token in B', function () {
        $inA = saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Alpha Ltd'], $this->by);
        app(ContractContext::class)->set($this->b);
        $inB = saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Bravo Ltd'], $this->by);

        expect(fn () => saveBuilderBlock('basic_info', $inB['key'], 'client_details', ['client_name' => 'Hijack'], $this->by, $inA['token']))->toThrow(ContractBlockChanged::class)
            ->and(fn () => saveBuilderBlock('basic_info', $inA['key'], 'client_details', ['client_name' => 'Hijack'], $this->by, $inA['token']))->toThrow(ContractBlockChanged::class);

        app(ContractContext::class)->set($this->a);
        saveBuilderBlock('basic_info', $inA['key'], 'client_details', ['client_name' => 'Alpha 2'], $this->by, $inA['token']);

        app(ContractContext::class)->set($this->b);
        expect(ContractPart::query()->sole()->blocks[0]['data']['client_name'])->toBe('Bravo Ltd');
    });
});

describe('groups', function () {
    it('keeps every block in exactly one group', function () {
        $seen = [];

        foreach (ContractGroup::cases() as $group) {
            foreach ($group->blocks() as $part => $types) {
                foreach ($types as $type) {
                    expect($seen)->not->toHaveKey("{$part}.{$type}");
                    $seen["{$part}.{$type}"] = $group->value;
                }
            }
        }

        expect(ContractGroup::Client->holds(ContractPartName::BasicInfo, 'client_details'))->toBeTrue()
            ->and(ContractGroup::Client->holds(ContractPartName::BasicInfo, 'who_pays'))->toBeFalse()
            ->and(ContractGroup::Payment->holds(ContractPartName::Payments, 'who_pays'))->toBeTrue()->and(ContractGroup::Returns->holds(ContractPartName::Returns, 'returns'))->toBeTrue()->and(ContractGroup::Delivery->holds(ContractPartName::Returns, 'returns'))->toBeFalse()
            ->and(ContractGroup::Invoicing->holds(ContractPartName::Invoices, 'invoice_schedule'))->toBeTrue();
    });

    it('lists exactly what is missing in a new group, then clears it', function () {
        $groups = app(ContractGroups::class);
        expect($groups->all()['client']['state'])->toBe('not_started')
            ->and($groups->all()['payment']['state'])->toBe('not_started');

        $saved = saveBuilderBlock('basic_info', null, 'client_details', ['client_name' => 'Bayside'], $this->by);
        $client = $groups->all()['client'];

        expect($client['state'])->toBe('needs_work')
            ->and(array_column($client['items'], 'field'))->toBe(['abn', 'contact_name', 'contact_email'])
            ->and($client['summary'])->toBe('3 required items');

        saveBuilderBlock('basic_info', $saved['key'], 'client_details', clientDetails('Bayside'), $this->by, $saved['token']);

        expect($groups->all()['client']['state'])->toBe('done');
    });
});
