<?php

use App\Auth\ClientPermissions as P;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->contract = Contract::factory()->create(['status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->contract);
    $this->by = builderStaff();
    $this->registry = app(BlockRegistry::class);
});

/** Normalises one block in a part and returns its stored data. */
function tidy(ContractPartName $part, string $type, array $data): array
{
    return app(BlockRegistry::class)->normalise($part, [['type' => $type, 'data' => $data]])[0]['data'];
}

it('refuses an unknown block type and a block that belongs to another part', function () {
    expect(fn () => $this->registry->normalise(ContractPartName::Delivery, [['type' => 'nonsense', 'data' => []]]))->toThrow(ContractRulesRefused::class)
        ->and(fn () => $this->registry->normalise(ContractPartName::Delivery, [['type' => 'who_pays', 'data' => ['payer_model' => 'employer', 'card_extras_allowed' => true]]]))->toThrow(ContractRulesRefused::class);
});

it('keeps only the keys a block declares', function () {
    $data = tidy(ContractPartName::Payments, 'who_pays', ['payer_model' => 'employer', 'card_extras_allowed' => '1', 'is_admin' => true, 'html' => '<b>x</b>']);

    expect($data)->toBe(['payer_model' => 'employer', 'card_extras_allowed' => true]);
});

it('refuses invalid data with the block’s name in the message', function () {
    try {
        tidy(ContractPartName::Payments, 'who_pays', ['payer_model' => 'everyone']);
        $this->fail('should be refused');
    } catch (ValidationException $invalid) {
        expect(collect($invalid->errors())->flatten()->first())->toStartWith('Who pays:');
    }
});

it('allows at most 20 blocks in a part', function () {
    $block = ['type' => 'custom_fields', 'data' => ['fields' => [['label' => 'Cost centre', 'type' => 'text', 'filled_by' => 'orderer']]]];

    expect($this->registry->normalise(ContractPartName::Ordering, array_fill(0, 20, $block)))->toHaveCount(20)
        ->and(fn () => $this->registry->normalise(ContractPartName::Ordering, array_fill(0, 21, $block)))->toThrow(ContractRulesRefused::class);
});

it('allows one of each one-only block in a part', function () {
    $block = ['type' => 'delivery', 'data' => ['destinations' => ['branch'], 'default_destination' => 'branch']];

    expect(fn () => $this->registry->normalise(ContractPartName::Delivery, [$block, $block]))->toThrow(ContractRulesRefused::class, 'only one');
});

it('gives each block and custom field a stable key and keeps it across saves', function () {
    $field = ['label' => 'Cost centre', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => ['invoice']];
    $first = saveBuilderPart('invoices', [['type' => 'custom_fields', 'data' => ['fields' => [$field]]]], $this->by);
    $block = $first->blocks[0];

    expect($block['key'])->toHaveLength(26)
        ->and($block['data']['fields'][0]['key'])->toHaveLength(26);

    $again = saveBuilderPart('invoices', [['type' => 'custom_fields', 'key' => $block['key'], 'data' => ['fields' => [[...$field, 'key' => $block['data']['fields'][0]['key'], 'label' => 'Cost center']]]]], $this->by);

    expect($again->blocks[0]['key'])->toBe($block['key'])
        ->and($again->blocks[0]['data']['fields'][0]['key'])->toBe($block['data']['fields'][0]['key'])
        ->and($again->blocks[0]['data']['fields'][0]['label'])->toBe('Cost center');
});

it('refuses a block key or field key the part does not hold', function () {
    $field = ['label' => 'Cost centre', 'type' => 'text', 'filled_by' => 'orderer'];

    expect(fn () => saveBuilderPart('invoices', [['type' => 'custom_fields', 'key' => '01JFORGEDKEYFORGEDKEY0000', 'data' => ['fields' => [$field]]]], $this->by))->toThrow(ContractRulesRefused::class)
        ->and(fn () => saveBuilderPart('invoices', [['type' => 'custom_fields', 'data' => ['fields' => [[...$field, 'key' => '01JFORGEDKEYFORGEDKEY0000']]]]], $this->by))->toThrow(ContractRulesRefused::class)
        ->and(ContractPart::query()->count())->toBe(0);
});

it('refuses a key that belongs to a block in another part', function () {
    $stored = saveBuilderPart('invoices', [['type' => 'custom_fields', 'data' => ['fields' => [['label' => 'A', 'type' => 'text', 'filled_by' => 'orderer']]]]], $this->by);

    expect(fn () => saveBuilderPart('ordering', [['type' => 'custom_fields', 'key' => $stored->blocks[0]['key'], 'data' => ['fields' => []]]], $this->by))->toThrow(ContractRulesRefused::class);
});

describe('custom fields', function () {
    it('holds at most 30 fields in a part, across blocks', function () {
        $fields = fn (int $count): array => array_map(fn (int $i): array => ['label' => "Field {$i}", 'type' => 'text', 'filled_by' => 'orderer'], range(1, $count));

        expect(saveBuilderPart('ordering', [['type' => 'custom_fields', 'data' => ['fields' => $fields(30)]]], $this->by)->blocks[0]['data']['fields'])->toHaveCount(30)
            ->and(fn () => saveBuilderPart('ordering', [['type' => 'custom_fields', 'data' => ['fields' => $fields(31)]]], $this->by))->toThrow(ValidationException::class)
            ->and(fn () => saveBuilderPart('ordering', [
                ['type' => 'custom_fields', 'data' => ['fields' => $fields(20)]],
                ['type' => 'custom_fields', 'data' => ['fields' => $fields(11)]],
            ], $this->by))->toThrow(ContractRulesRefused::class, '30');
    });

    it('limits labels and choices, strips control characters and needs choices for a list', function () {
        $field = ['label' => "Cost\x00 centre\x07", 'type' => 'choice', 'filled_by' => 'orderer', 'choices' => ['A', 'B']];

        expect(tidy(ContractPartName::Ordering, 'custom_fields', ['fields' => [$field]])['fields'][0])
            ->toMatchArray(['label' => 'Cost centre', 'choices' => ['A', 'B'], 'required' => false])
            ->and(fn () => tidy(ContractPartName::Ordering, 'custom_fields', ['fields' => [[...$field, 'label' => str_repeat('x', 61)]]]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Ordering, 'custom_fields', ['fields' => [[...$field, 'choices' => array_map(fn ($i) => "C{$i}", range(1, 51))]]]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Ordering, 'custom_fields', ['fields' => [[...$field, 'choices' => []]]]))->toThrow(ContractRulesRefused::class)
            ->and(fn () => tidy(ContractPartName::Ordering, 'custom_fields', ['fields' => [[...$field, 'type' => 'nonsense']]]))->toThrow(ValidationException::class);
    });

    it('drops choices from a field that is not a list', function () {
        $data = tidy(ContractPartName::Ordering, 'custom_fields', ['fields' => [['label' => 'PO', 'type' => 'text', 'filled_by' => 'orderer', 'choices' => ['x']]]]);

        expect($data['fields'][0]['choices'])->toBe([]);
    });
});

describe('access ceiling', function () {
    it('accepts only the client permission list', function () {
        expect(tidy(ContractPartName::ClientAccess, 'access_ceiling', ['permissions' => [P::ORDER_OWN]])['permissions'])->toBe([P::ORDER_OWN])
            ->and(fn () => tidy(ContractPartName::ClientAccess, 'access_ceiling', ['permissions' => ['catalogue.edit-prices']]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::ClientAccess, 'access_ceiling', ['permissions' => ['restore.anything']]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::ClientAccess, 'access_ceiling', ['permissions' => []]))->toThrow(ValidationException::class);
    });
});

describe('basic info', function () {
    it('needs a client name, a sensible end date and a real contact email', function () {
        expect(fn () => tidy(ContractPartName::BasicInfo, 'client_details', ['client_name' => '']))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::BasicInfo, 'client_details', ['client_name' => 'A', 'contact_email' => 'nope']))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::BasicInfo, 'contract_dates', ['ends_on' => '01/01/2027']))->toThrow(ValidationException::class)
            ->and(tidy(ContractPartName::BasicInfo, 'contract_dates', ['ends_on' => '']))->toBe(['ends_on' => null])
            // An older block that still holds a start date is read without error: the start date is dropped.
            ->and(tidy(ContractPartName::BasicInfo, 'contract_dates', ['starts_on' => '2027-01-01', 'ends_on' => '2027-06-30']))->toBe(['ends_on' => '2027-06-30']);
    });
});

describe('money and numbers', function () {
    it('checks windows and allowance settings', function () {
        expect(fn () => tidy(ContractPartName::Ordering, 'who_can_order', ['who_orders' => 'both', 'order_edit_hours' => 721]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Ordering, 'who_can_order', ['who_orders' => 'none', 'order_edit_hours' => 24]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Ordering, 'allowance', ['period_months' => 7, 'reset_basis' => 'anniversary', 'retroactive_policy' => 'cover', 'cover_days' => 60]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Ordering, 'allowance', ['period_months' => 12, 'reset_basis' => 'fixed_date', 'retroactive_policy' => 'cover', 'cover_days' => 60]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Ordering, 'approval', ['mode' => 'su', 'expiry_days' => 0]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Returns, 'returns', ['return_days' => 30, 'reasons' => []]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Invoices, 'invoice_schedule', ['billing_cycle_days' => 21, 'recipient_name' => 'A', 'recipient_email' => 'a@example.com', 'payment_terms_days' => 14]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Invoices, 'invoice_schedule', ['recipient_name' => 'A', 'recipient_email' => 'a@example.com', 'payment_terms_days' => 14]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Invoices, 'invoice_schedule', ['frequency' => 'yearly', 'billing_cycle_days' => 14, 'recipient_name' => 'A', 'recipient_email' => 'a@example.com', 'payment_terms_days' => 14]))->toThrow(ValidationException::class)
            ->and(tidy(ContractPartName::Invoices, 'invoice_schedule', ['billing_cycle_days' => '14', 'recipient_name' => 'A', 'recipient_email' => 'a@example.com', 'payment_terms_days' => 14])['billing_cycle_days'])->toBe(14);
    });
});

describe('delivery', function () {
    it('keeps 12C’s shape and puts the default first', function () {
        $data = tidy(ContractPartName::Delivery, 'delivery', ['destinations' => ['branch', 'person'], 'default_destination' => 'person']);

        expect($data['destinations'])->toBe(['person', 'branch']);
    });

    it('allows the person’s own address only when listed, and needs a default among the places', function () {
        expect(tidy(ContractPartName::Delivery, 'delivery', ['destinations' => ['person'], 'default_destination' => 'person'])['destinations'])->toBe(['person'])
            ->and(fn () => tidy(ContractPartName::Delivery, 'delivery', ['destinations' => ['branch'], 'default_destination' => 'person']))->toThrow(ContractRulesRefused::class)
            ->and(fn () => tidy(ContractPartName::Delivery, 'delivery', ['destinations' => ['home'], 'default_destination' => 'home']))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Delivery, 'delivery', ['destinations' => [], 'default_destination' => 'branch']))->toThrow(ValidationException::class);
    });
});

describe('freight', function () {
    it('free freight keeps no charge settings', function () {
        $data = tidy(ContractPartName::Delivery, 'freight', ['mode' => 'free', 'charge_basis' => 'flat_per_order', 'flat_cents' => 990, 'free_over_cents' => 5000]);

        expect($data)->toBe(['mode' => 'free', 'charge_basis' => null, 'flat_cents' => null, 'weight_bands' => [], 'free_over_cents' => null, 'price_includes_shipping' => []]);
    });

    it('included in the item price adds no freight line settings at all', function () {
        $data = tidy(ContractPartName::Delivery, 'freight', ['mode' => 'included', 'charge_basis' => 'weight_band', 'weight_bands' => [['up_to_grams' => 500, 'price_cents' => 800]], 'flat_cents' => 700]);

        expect($data)->toBe(['mode' => 'included', 'charge_basis' => null, 'flat_cents' => null, 'weight_bands' => [], 'free_over_cents' => null, 'price_includes_shipping' => []]);
    });

    it('stores a flat charge per order and per delivery address in integer cents', function (string $basis) {
        $data = tidy(ContractPartName::Delivery, 'freight', ['mode' => 'employee', 'charge_basis' => $basis, 'flat_cents' => '1250', 'free_over_cents' => '20000']);

        expect($data)->toMatchArray(['mode' => 'employee', 'charge_basis' => $basis, 'flat_cents' => 1250, 'free_over_cents' => 20000]);
    })->with(['flat_per_order', 'flat_per_address']);

    it('needs a charge when the employer or the person pays', function (string $mode) {
        expect(fn () => tidy(ContractPartName::Delivery, 'freight', ['mode' => $mode]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Delivery, 'freight', ['mode' => $mode, 'charge_basis' => 'flat_per_order']))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Delivery, 'freight', ['mode' => $mode, 'charge_basis' => 'flat_per_order', 'flat_cents' => -1]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Delivery, 'freight', ['mode' => $mode, 'charge_basis' => 'flat_per_order', 'flat_cents' => 12.5]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::Delivery, 'freight', ['mode' => $mode, 'charge_basis' => 'weight_band']))->toThrow(ValidationException::class);
    })->with(['employer', 'employee']);

    it('sorts weight bands by weight and refuses repeated weights', function () {
        $bands = [['up_to_grams' => 5000, 'price_cents' => 1500], ['up_to_grams' => 500, 'price_cents' => 800]];
        $data = tidy(ContractPartName::Delivery, 'freight', ['mode' => 'employer', 'charge_basis' => 'weight_band', 'weight_bands' => $bands]);

        expect(array_column($data['weight_bands'], 'up_to_grams'))->toBe([500, 5000])
            ->and(fn () => tidy(ContractPartName::Delivery, 'freight', ['mode' => 'employer', 'charge_basis' => 'weight_band', 'weight_bands' => [...$bands, ['up_to_grams' => 500, 'price_cents' => 1]]]))->toThrow(ContractRulesRefused::class);
    });

    it('marks products whose price includes shipping, only from this contract', function () {
        $mine = builderProduct();
        $other = Contract::factory()->create();
        $theirs = inContract($other, fn () => builderProduct('Other jacket'));
        $freight = ['mode' => 'employer', 'charge_basis' => 'flat_per_order', 'flat_cents' => 900];

        expect(tidy(ContractPartName::Delivery, 'freight', [...$freight, 'price_includes_shipping' => [$mine]])['price_includes_shipping'])->toBe([$mine])
            ->and(fn () => tidy(ContractPartName::Delivery, 'freight', [...$freight, 'price_includes_shipping' => [$theirs]]))->toThrow(ContractRulesRefused::class);
    });
});

describe('decoration', function () {
    beforeEach(function () {
        $this->product = builderProduct();
        $this->decoration = ['decorations' => [['name' => 'Company logo', 'position' => 'left_chest', 'method' => 'embroidery', 'artwork_ref' => 'LOGO-1']], 'lead_time_days' => 3, 'no_change_of_mind_returns' => true, 'employer_always_pays' => false];
    });

    it('stores per-product decoration prices in integer cents, and 0 when included', function () {
        $data = tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'applies' => [
            ['product_id' => $this->product, 'decoration' => 'Company logo', 'mandatory' => '1', 'price_cents' => '650'],
        ]]);

        expect($data['applies'][0])->toBe(['product_id' => $this->product, 'decoration' => 'Company logo', 'mandatory' => true, 'price_cents' => 650])
            ->and($data['lead_time_days'])->toBe(3)
            ->and($data['no_change_of_mind_returns'])->toBeTrue()
            ->and($data['employer_always_pays'])->toBeFalse()
            ->and(tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'applies' => [['product_id' => $this->product, 'decoration' => 'Company logo', 'mandatory' => false, 'price_cents' => 0]]])['applies'][0]['price_cents'])->toBe(0);
    });

    it('refuses bad prices and lead times', function () {
        $row = ['product_id' => $this->product, 'decoration' => 'Company logo', 'mandatory' => true, 'price_cents' => 650];

        expect(fn () => tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'applies' => [[...$row, 'price_cents' => -1]]]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'applies' => [[...$row, 'price_cents' => 6.5]]]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'applies' => [[...$row, 'price_cents' => 'free']]]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'lead_time_days' => -1, 'applies' => []]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'lead_time_days' => 61, 'applies' => []]))->toThrow(ValidationException::class)
            ->and(fn () => tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'lead_time_days' => 1.5, 'applies' => []]))->toThrow(ValidationException::class);
    });

    it('refuses an unknown decoration, a repeated price and another contract’s product', function () {
        $row = ['product_id' => $this->product, 'decoration' => 'Company logo', 'mandatory' => true, 'price_cents' => 650];
        $theirs = inContract(Contract::factory()->create(), fn () => builderProduct('Other jacket'));

        expect(fn () => tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'applies' => [[...$row, 'decoration' => 'Ghost logo']]]))->toThrow(ContractRulesRefused::class)
            ->and(fn () => tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'applies' => [$row, $row]]))->toThrow(ContractRulesRefused::class)
            ->and(fn () => tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'applies' => [[...$row, 'product_id' => $theirs]]]))->toThrow(ContractRulesRefused::class);
    });

    it('keeps the no-change-of-mind returns rule on by default for the form, and lets staff turn it off', function () {
        $off = tidy(ContractPartName::ProductsPrices, 'decoration', [...$this->decoration, 'no_change_of_mind_returns' => false, 'applies' => []]);

        expect($off['no_change_of_mind_returns'])->toBeFalse();

        $block = app(BlockRegistry::class)->find(ContractPartName::ProductsPrices, 'decoration');
        $default = collect($block->fields())->first(fn ($field) => $field->getName() === 'no_change_of_mind_returns')->getDefaultState();

        expect($default)->toBeTrue();
    });
});

it('lists what stops a part going live', function () {
    expect($this->registry->missing(ContractPartName::Returns, []))->toBe(['A contract can’t go live without a returns rule.'])
        ->and($this->registry->missing(ContractPartName::Ordering, [['type' => 'custom_fields', 'key' => 'k', 'data' => ['fields' => []]]]))->toBe(['Add the “Who can order” block.', 'Add the “Approval” block.', 'Finish the “Add your own fields” block.']);
});

it('saves a part only for staff who may change contracts', function () {
    $viewer = staffWith(['ViewAny:Contract']);
    $blocks = builderBlocks()['returns'];

    expect(fn () => saveBuilderPart('returns', $blocks, $viewer))->toThrow(AuthorizationException::class)
        ->and(fn () => saveBuilderPart('returns', $blocks, staffMember()))->toThrow(AuthorizationException::class)
        ->and(fn () => saveBuilderPart('returns', $blocks, staffMember(mfa: false, roles: ['super_admin'])))->toThrow(AuthorizationException::class)
        ->and(saveBuilderPart('returns', $blocks, $this->by)->blocks[0]['data']['return_days'])->toBe(30);
});

it('refuses to change an archived contract, and lets an ended one be drafted for an extension', function () {
    $this->contract->forceFill(['status' => ContractStatus::Archived])->save();
    expect(fn () => saveBuilderPart('returns', builderBlocks()['returns'], $this->by))->toThrow(ContractRulesRefused::class);

    $this->contract->forceFill(['status' => ContractStatus::Ended])->save();
    $saved = saveBuilderPart('returns', builderBlocks()['returns'], $this->by);

    // The stored JSON may order a block's keys differently (jsonb), so compare the part and the block's type and data, not the arrays.
    $stored = ContractPart::query()->where('part', 'returns')->firstOrFail()->blocks;
    expect($stored)->toHaveCount(count($saved->blocks))->and($stored[0]['type'])->toBe($saved->blocks[0]['type'])->and($stored[0]['data'])->toEqual($saved->blocks[0]['data']);
});

describe('approval block', function () {
    it('keeps each mode the order engine knows, and the approver only for over-allowance orders', function () {
        foreach (['none', 'su', 'client_admin', 'both'] as $mode) {
            expect(tidy(ContractPartName::Ordering, 'approval', ['mode' => $mode, 'over_allocation_approver' => 'client_admin', 'expiry_days' => 14]))
                ->toBe(['mode' => $mode, 'over_allocation_approver' => null, 'expiry_days' => 14]);
        }

        expect(tidy(ContractPartName::Ordering, 'approval', ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'client_admin', 'expiry_days' => 14]))
            ->toBe(['mode' => 'over_allocation_only', 'over_allocation_approver' => 'client_admin', 'expiry_days' => 14]);
    });

    it('refuses the manager approver, an unknown mode or approver, the old approver key, and a missing approver for over-allowance orders', function (array $data) {
        tidy(ContractPartName::Ordering, 'approval', $data);
    })->with([
        'manager as mode' => [['mode' => 'manager', 'expiry_days' => 14]],
        'manager as approver' => [['mode' => 'over_allocation_only', 'over_allocation_approver' => 'manager', 'expiry_days' => 14]],
        'unknown mode' => [['mode' => 'whenever', 'expiry_days' => 14]],
        'no mode' => [['expiry_days' => 14]],
        'the old key alone' => [['approver' => 'client_admin', 'expiry_days' => 14]],
        'no approver for over-allowance orders' => [['mode' => 'over_allocation_only', 'expiry_days' => 14]],
    ])->throws(ValidationException::class);

    it('refuses an unknown payer model and a missing card setting', function (array $data) {
        tidy(ContractPartName::Payments, 'who_pays', $data);
    })->with([
        'unknown model' => [['payer_model' => 'everyone', 'card_extras_allowed' => true]],
        'old keys' => [['card_extras' => true]],
        'no card setting' => [['payer_model' => 'allowance']],
    ])->throws(ValidationException::class);
});
