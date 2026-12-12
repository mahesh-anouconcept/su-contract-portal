<?php

use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSettings;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Exceptions\ContractMismatch;
use App\Exceptions\MissingContractContext;
use App\Models\Audit;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    $this->b = Contract::factory()->create(['name' => 'Bravo', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->a);
    $this->by = builderStaff();
});

describe('storage and audit', function () {
    it('saves the blocks of a part in order and audits them before and after', function () {
        $first = saveBuilderPart('invoices', [
            ['type' => 'custom_fields', 'data' => ['fields' => [['label' => 'Cost centre', 'type' => 'text', 'filled_by' => 'orderer']]]],
            ['type' => 'invoice_schedule', 'data' => builderBlocks()['invoices'][0]['data']],
        ], $this->by);

        $created = Audit::query()->where('auditable_type', $first->getMorphClass())->where('event', 'created')->sole();
        expect(array_column(json_decode($created->new_values['blocks'], true), 'type'))->toBe(['custom_fields', 'invoice_schedule'])
            ->and($created->contract_id)->toBe($this->a->id)
            ->and($created->user_id)->toBe($this->by->id);

        $reordered = array_reverse($first->fresh()->blocks);
        saveBuilderPart('invoices', $reordered, $this->by);

        $updated = Audit::query()->where('auditable_type', $first->getMorphClass())->where('event', 'updated')->sole();
        expect(array_column(json_decode($updated->old_values['blocks'], true), 'type'))->toBe(['custom_fields', 'invoice_schedule'])
            ->and(array_column(json_decode($updated->new_values['blocks'], true), 'type'))->toBe(['invoice_schedule', 'custom_fields']);
    });

    it('keeps one row per part and updates it', function () {
        saveBuilderPart('returns', builderBlocks()['returns'], $this->by);
        saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 14, 'reasons' => ['Faulty']]]], $this->by);

        expect(ContractPart::query()->count())->toBe(1)
            ->and(ContractPart::query()->first()->blocks[0]['data']['return_days'])->toBe(14);
    });

    it('refuses a second row for the same part, at the database too', function () {
        saveBuilderPart('returns', builderBlocks()['returns'], $this->by);
        $duplicate = new ContractPart;

        expect(fn () => DB::table('contract_parts')->insert(['contract_id' => $this->a->id, 'part' => 'returns', 'blocks' => '[]']))->toThrow(QueryException::class)
            ->and(fn () => DB::table('contract_parts')->insert(['contract_id' => $this->a->id, 'part' => 'nonsense', 'blocks' => '[]']))->toThrow(QueryException::class);
    });

    it('refuses an unknown part name before anything is written', function () {
        expect(fn () => app(ContractParts::class)->save(ContractPartName::from('nonsense'), [], $this->by, ''))->toThrow(ValueError::class)
            ->and(ContractPart::query()->count())->toBe(0);
    });

    it('refuses blocks written straight to the model that fail the rules', function () {
        $part = new ContractPart;
        $part->forceFill(['part' => ContractPartName::Returns, 'blocks' => [['type' => 'bogus', 'data' => []]]]);

        expect(fn () => $part->save())->toThrow(ContractRulesRefused::class)
            ->and(ContractPart::query()->count())->toBe(0);
    });
});

describe('basic info feeds the contract', function () {
    it('copies the client name and end date to the contract, and clears the end date when the block goes', function () {
        saveBuilderPart('basic_info', builderBlocks()['basic_info'], $this->by);

        expect($this->a->fresh())->client_name->toBe('Harbour Hotels')->and($this->a->fresh()->ends_on->toDateString())->toBe('2028-12-31');

        saveBuilderPart('basic_info', [builderBlocks()['basic_info'][0]], $this->by);

        expect($this->a->fresh()->ends_on)->toBeNull();

        $update = Audit::query()->where('auditable_type', $this->a->getMorphClass())->where('event', 'updated')->latest('id')->first();
        expect($update->old_values)->toHaveKey('ends_on');
    });

    it('writes the part and the contract together or not at all', function () {
        saveBuilderPart('basic_info', builderBlocks()['basic_info'], $this->by);

        // The contract row can't take a client name this long, so the contract write fails after the part's.
        DB::statement('alter table contracts alter column client_name type varchar(20)');

        expect(fn () => saveBuilderPart('basic_info', [['type' => 'client_details', 'data' => ['client_name' => 'A rather long client name']]], $this->by))->toThrow(QueryException::class);

        $stored = ContractPart::query()->where('part', 'basic_info')->first();
        expect($stored->blocks[0]['data']['client_name'])->toBe('Harbour Hotels')
            ->and($this->a->fresh()->client_name)->toBe('Harbour Hotels');
    });
});

describe('live contracts stay complete', function () {
    beforeEach(function () {
        completeContract($this->by);
        $this->a->forceFill(['status' => ContractStatus::Live])->save();
    });

    it('refuses a save that removes a required block, with a plain reason', function () {
        expect(fn () => saveBuilderPart('returns', [], $this->by))->toThrow(ContractRulesRefused::class, 'can’t be removed')
            ->and(fn () => saveBuilderPart('delivery', [['type' => 'freight', 'data' => ['mode' => 'free']]], $this->by))->toThrow(ContractRulesRefused::class, 'Delivery')
            ->and(ContractPart::query()->where('part', 'returns')->first()->blocks)->not->toBe([]);
    });

    it('still allows an edit that keeps the part complete', function () {
        $part = saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 60, 'reasons' => ['Faulty']]]], $this->by);

        expect($part->blocks[0]['data']['return_days'])->toBe(60);
    });

    it('applies the same rule to a restored snapshot written to the model', function () {
        $part = ContractPart::query()->where('part', 'returns')->first();
        $part->blocks = [];

        expect(fn () => $part->save())->toThrow(ContractRulesRefused::class);
    });
});

describe('two contracts', function () {
    beforeEach(function () {
        saveBuilderPart('returns', builderBlocks()['returns'], $this->by);
        $this->partA = ContractPart::query()->where('part', 'returns')->sole();
        inContract($this->b, fn () => saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 7, 'reasons' => ['Faulty']]]], $this->by));
        $this->partB = inContract($this->b, fn () => ContractPart::query()->sole());
    });

    it('never finds another contract’s part by id', function () {
        expect(fn () => ContractPart::query()->findOrFail($this->partB->id))->toThrow(ModelNotFoundException::class)
            ->and(ContractPart::query()->count())->toBe(1)
            ->and(app(ContractParts::class)->all())->toHaveCount(1);
    });

    it('refuses to move or rewrite another contract’s part', function () {
        $stolen = ContractPart::query()->withoutGlobalScopes()->find($this->partB->id);

        expect(fn () => $stolen->forceFill(['blocks' => []])->save())->toThrow(ContractMismatch::class)
            ->and(fn () => $this->partA->forceFill(['contract_id' => $this->b->id])->save())->toThrow(ContractMismatch::class)
            ->and(fn () => ContractPart::query()->withoutGlobalScopes()->find($this->partB->id)->delete())->toThrow(ContractMismatch::class)
            ->and(DB::table('contract_parts')->where('id', $this->partB->id)->value('contract_id'))->toBe($this->b->id);
    });

    it('saves into the contract in context only', function () {
        saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 21, 'reasons' => ['Faulty']]]], $this->by);

        expect(inContract($this->b, fn () => ContractPart::query()->sole()->blocks[0]['data']['return_days']))->toBe(7)
            ->and($this->partA->fresh()->blocks[0]['data']['return_days'])->toBe(21);
    });

    it('fails closed without a contract context', function () {
        app(ContractContext::class)->clear();

        expect(fn () => saveBuilderPart('returns', builderBlocks()['returns'], $this->by))->toThrow(MissingContractContext::class)
            ->and(fn () => ContractPart::query()->count())->toThrow(MissingContractContext::class);
    });
});

describe('the settings reader', function () {
    it('reads blocks by part and by type, with empty parts as empty lists', function () {
        completeContract($this->by);
        $settings = app(ContractSettings::class);

        expect($settings->block('who_pays'))->toBe(['payer_model' => 'allowance', 'card_extras_allowed' => true])
            ->and($settings->block('freight'))->toBeNull()
            ->and($settings->blocks(ContractPartName::Returns))->toHaveCount(1)
            ->and(array_keys($settings->parts()))->toBe(ContractPartName::values());
    });

    it('is cached and cleared by a save, and only once the save commits', function () {
        saveBuilderPart('returns', builderBlocks()['returns'], $this->by);
        $settings = app(ContractSettings::class);
        $settings->parts();

        DB::enableQueryLog();
        $settings->parts();
        expect(DB::getQueryLog())->toBe([]);

        saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 9, 'reasons' => ['Faulty']]]], $this->by);
        expect($settings->block('returns')['return_days'])->toBe(9);
    });

    it('keeps the cache when a save rolls back', function () {
        saveBuilderPart('returns', builderBlocks()['returns'], $this->by);
        $settings = app(ContractSettings::class);
        $settings->parts();

        expect(fn () => saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 999, 'reasons' => ['Faulty']]]], $this->by))->toThrow(ValidationException::class);

        DB::enableQueryLog();
        expect($settings->block('returns')['return_days'])->toBe(30)->and(DB::getQueryLog())->toBe([]);
    });

    it('keeps each contract’s settings apart', function () {
        saveBuilderPart('returns', builderBlocks()['returns'], $this->by);
        inContract($this->b, fn () => saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 7, 'reasons' => ['Faulty']]]], $this->by));

        expect(app(ContractSettings::class)->block('returns')['return_days'])->toBe(30)
            ->and(inContract($this->b, fn () => app(ContractSettings::class)->block('returns')['return_days']))->toBe(7);
    });

    it('does not clear the cache while the save sits in an outer transaction that rolls back', function () {
        saveBuilderPart('returns', builderBlocks()['returns'], $this->by);
        $settings = app(ContractSettings::class);
        $settings->parts();

        try {
            DB::transaction(function () {
                saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 5, 'reasons' => ['Faulty']]]], $this->by);
                throw new RuntimeException('roll back');
            });
        } catch (RuntimeException) {
        }

        DB::enableQueryLog();
        expect($settings->block('returns')['return_days'])->toBe(30)->and(DB::getQueryLog())->toBe([]);
    });
});

it('refuses a save from a screen that loaded the tab before someone else changed it, and keeps their edit', function () {
    $loaded = app(ContractParts::class)->token(ContractPartName::Returns);

    saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 10, 'reasons' => ['Faulty']]]], $this->by, $loaded);

    expect(fn () => saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 99, 'reasons' => ['Late']]]], $this->by, $loaded))
        ->toThrow(ContractRulesRefused::class, 'Someone else changed this tab. Reload to see their changes.')
        ->and(ContractPart::query()->where('part', 'returns')->sole()->blocks[0]['data']['return_days'])->toBe(10);
});

it('clears the cached settings whenever a part is saved or deleted, not only through ContractParts', function () {
    saveBuilderPart('returns', [['type' => 'returns', 'data' => ['return_days' => 10, 'reasons' => ['Faulty']]]], $this->by);
    expect(app(ContractSettings::class)->block('returns')['return_days'])->toBe(10);

    $part = ContractPart::query()->where('part', 'returns')->sole();
    $part->forceFill(['blocks' => [['type' => 'returns', 'key' => $part->blocks[0]['key'], 'data' => ['return_days' => 11, 'reasons' => ['Faulty']]]]])->save();
    expect(app(ContractSettings::class)->block('returns')['return_days'])->toBe(11);

    ContractPart::query()->where('part', 'returns')->sole()->delete();
    expect(app(ContractSettings::class)->block('returns'))->toBeNull();
});
