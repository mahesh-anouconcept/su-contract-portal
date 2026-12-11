<?php

use App\ContractEngine\CheckoutFields;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\Enums\AllowanceMode;
use App\Enums\FieldShowsOn;
use App\Models\ContractVersion;
use App\Models\OrderDetail;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;

/**
 * This file tests the version service and the snapshot checks themselves, below the builder, so it
 * freezes parts directly. No rule of the order engine is read from a version made here.
 *
 * @param  array<string, mixed>|null  $parts
 * @param  array<string, int>  $windows
 */
function publishSnapshotDirect(?array $parts = null, array $windows = [], ?string $on = null, AllowanceMode $mode = AllowanceMode::NextReset, ?Staff $by = null): ContractVersion
{
    $by ??= superAdmin();

    return asStaff($by, fn () => app(ContractVersions::class)->publish(
        $parts ?? contractParts(), $windows, $on ?? now('Australia/Sydney')->toDateString(), $mode, $by,
    ));
}

beforeEach(function () {
    $this->world = clientWorld(published: false);
});

function fieldsVersion(array $fields): ContractVersion
{
    return publishSnapshotDirect(contractParts(['branch'], $fields));
}

/** @return array<string, string> errors, or [] when valid */
function fieldErrors(ContractVersion $version, array $input): array
{
    try {
        CheckoutFields::validate($version, $input);

        return [];
    } catch (ValidationException $invalid) {
        return array_map(fn (array $messages) => $messages[0], $invalid->errors());
    }
}

describe('validation built from the stored definition', function () {
    it('checks each field type, required and optional', function (string $type, array $extra, mixed $good, mixed $bad) {
        $required = fieldsVersion([orderField('f', $type, true, $extra)]);
        $optional = fieldsVersion([orderField('g', $type, false, $extra)]);

        expect(fieldErrors($required, ['f' => $good]))->toBe([])
            ->and(fieldErrors($required, ['f' => $bad]))->toHaveKey('fields.f')
            ->and(fieldErrors($required, []))->toHaveKey('fields.f')
            ->and(fieldErrors($optional, []))->toBe([])
            ->and(fieldErrors($optional, ['g' => $bad]))->toHaveKey('fields.g');
    })->with([
        'text' => ['text', [], 'CC-1042', str_repeat('x', 201)],
        'number' => ['number', [], '1250', 'twelve'],
        'date' => ['date', [], '2027-02-01', '01/02/2027'],
        'choice' => ['choice', ['choices' => ['Day shift', 'Night shift']], 'Night shift', 'Weekend shift'],
        'yes or no' => ['yes_no', [], true, 'maybe'],
    ]);

    it('accepts decimals and negatives in a number field and refuses the rest', function () {
        $version = fieldsVersion([orderField('n', 'number', true)]);

        foreach (['7.5', '-3', '12'] as $good) {
            expect(fieldErrors($version, ['n' => $good]))->toBe([]);
        }

        foreach (['1e5', 'abc', '1.234', str_repeat('9', 13)] as $bad) {
            expect(fieldErrors($version, ['n' => $bad]))->toHaveKey('fields.n');
        }
    });

    it('refuses control characters or spaces alone in a required field', function () {
        $version = fieldsVersion([orderField('t', 'text', true)]);

        foreach (["\x01", "\x01\x02", '   ', " \t\x01 "] as $empty) {
            expect(fieldErrors($version, ['t' => $empty]))->toHaveKey('fields.t');
        }
    });

    it('names the field by its label in the message', function () {
        $version = fieldsVersion([orderField('cost_centre', 'text', true)]);

        expect(fieldErrors($version, [])['fields.cost_centre'])->toContain('Cost centre');
    });

    it('stores label and value, ignores forged and staff-only fields, and keeps the value plain text', function () {
        $version = fieldsVersion([
            orderField('po_number', 'text', true),
            orderField('night', 'yes_no'),
            ['key' => 'su_ref', 'label' => 'SU reference', 'type' => 'text', 'filled_by' => 'southern_uniforms', 'shows_on' => ['invoice'], 'required' => true],
        ]);

        $stored = CheckoutFields::validate($version, ['po_number' => " PO-77\u{0007} ", 'night' => '0', 'su_ref' => 'forged', 'extra' => 'forged', '__proto__' => 'x']);

        expect($stored)->toBe([
            ['key' => 'po_number', 'label' => 'Po number', 'type' => 'text', 'value' => 'PO-77', 'shows_on' => ['order_form', 'invoice']],
            ['key' => 'night', 'label' => 'Night', 'type' => 'yes_no', 'value' => 'No', 'shows_on' => ['order_form', 'invoice']],
        ])->and(array_column(CheckoutFields::forOrderer($version), 'key'))->toBe(['po_number', 'night']);
    });

    it('saves the values on the order and shows each where its settings say', function () {
        fieldsVersion([
            orderField('po_number', 'text', true, ['shows_on' => ['order_form', 'invoice']]),
            orderField('employee_id', 'text', true, ['shows_on' => ['packing_slip']]),
        ]);
        actAs($this->world['eastUser']);

        $detail = app(ContractVersions::class)->pinOrder(lunarOrder()->id, ['po_number' => 'PO-1', 'employee_id' => 'E-9']);
        $detail = OrderDetail::query()->findOrFail($detail->id);

        expect($detail->fieldsShownOn(FieldShowsOn::Invoice))->toBe([['label' => 'Po number', 'value' => 'PO-1']])
            ->and($detail->fieldsShownOn(FieldShowsOn::PackingSlip))->toBe([['label' => 'Employee id', 'value' => 'E-9']]);
    });

    it('saves nothing when a value is invalid', function () {
        fieldsVersion([orderField('po_number', 'text', true)]);
        actAs($this->world['eastUser']);

        expect(fn () => app(ContractVersions::class)->pinOrder(lunarOrder()->id, []))->toThrow(ValidationException::class)
            ->and(OrderDetail::query()->count())->toBe(0);
    });
});

describe('field definitions at publish', function () {
    it('keeps labels as plain text, a script label included', function () {
        $version = fieldsVersion([orderField('x', 'choice', false, ['label' => "<script>alert(1)</script>\u{0000}", 'choices' => ['<b>Bold</b>']])]);
        $field = ContractSnapshot::customFields($version->snapshot)[0];

        expect($field['label'])->toBe('<script>alert(1)</script>')->and($field['choices'])->toBe(['<b>Bold</b>']);
    });

    it('drops settings it does not know', function () {
        $version = fieldsVersion([orderField('x', 'text', false, ['html' => true, 'choices' => ['ignored']])]);

        expect(ContractSnapshot::customFields($version->snapshot)[0])->toBe([
            'key' => 'x', 'label' => 'X', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => ['order_form', 'invoice'], 'required' => false, 'choices' => [],
        ]);
    });

    it('gives a field without a key a new one', function () {
        $field = orderField('x');
        unset($field['key']);

        expect(ContractSnapshot::customFields(fieldsVersion([$field])->snapshot)[0]['key'])->toHaveLength(26);
    });

    it('refuses badly set-up fields and nothing is published', function (array $field) {
        expect(fn () => fieldsVersion([$field]))->toThrow(ContractRulesRefused::class)
            ->and(ContractVersion::query()->count())->toBe(0);
    })->with([
        'no label' => [orderField('x', 'text', false, ['label' => '  '])],
        'label too long' => [orderField('x', 'text', false, ['label' => str_repeat('a', 61)])],
        'unknown type' => [orderField('x', 'html')],
        'unknown filler' => [orderField('x', 'text', false, ['filled_by' => 'anyone'])],
        'unknown place' => [orderField('x', 'text', false, ['shows_on' => ['email']])],
        'choice with no choices' => [orderField('x', 'choice')],
        'duplicate choices' => [orderField('x', 'choice', false, ['choices' => ['A', 'A']])],
        'too many choices' => [orderField('x', 'choice', false, ['choices' => array_map(fn ($i) => "C{$i}", range(1, 51))])],
        'bad key' => [orderField('x y')],
    ]);

    it('refuses more than 30 fields in a part, and duplicate keys', function () {
        expect(fn () => fieldsVersion(array_map(fn ($i) => orderField("f{$i}"), range(1, 31))))->toThrow(ContractRulesRefused::class, '30');
        expect(fn () => fieldsVersion([orderField('same'), orderField('same')]))->toThrow(ContractRulesRefused::class, 'own key');
    });
});

describe('delivery block at publish', function () {
    it('refuses a contract without exactly one valid delivery rule', function (array $parts) {
        publishSnapshotDirect($parts);
    })->with([
        'no delivery block' => [['ordering' => []]],
        'two delivery blocks' => [['delivery' => [['type' => 'delivery', 'data' => ['destinations' => ['branch']]], ['type' => 'delivery', 'data' => ['destinations' => ['person']]]]]],
        'no destinations' => [contractParts([])],
        'unknown destination' => [contractParts(['moon'])],
        'repeated destination' => [contractParts(['branch', 'branch'])],
        'delivery block in another part' => [[...contractParts(), 'payments' => [['type' => 'delivery', 'data' => ['destinations' => ['branch']]]]]],
        'unknown part' => [[...contractParts(), 'secrets' => []]],
    ])->throws(ContractRulesRefused::class);

    it('keeps home delivery as an option a contract may turn on', function () {
        $version = publishSnapshotDirect(contractParts(['person', 'branch']));

        expect(ContractSnapshot::deliveryDestinations($version->snapshot)[0]->value)->toBe('person');
    });

    it('refuses time windows out of range', function (array $windows) {
        publishSnapshotDirect(windows: $windows);
    })->with([[['return_days' => -1]], [['approval_expiry_days' => 0]], [['order_edit_hours' => 'soon']], [['cover_days' => 366]]])
        ->throws(ContractRulesRefused::class);
});

it('refuses a key used twice across parts and blocks', function () {
    $parts = contractParts(['branch'], [orderField('dup')]);
    $parts['invoices'] = [['type' => 'custom_fields', 'key' => 'dup', 'data' => ['fields' => []]]];

    publishSnapshotDirect($parts);
})->throws(ContractRulesRefused::class, 'own key');
