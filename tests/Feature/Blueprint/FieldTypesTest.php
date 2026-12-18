<?php

use App\ContractEngine\CheckoutFields;
use App\ContractEngine\Components\FieldSettings;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Support\ContractContext;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->a = Contract::factory()->create(['name' => 'Alpha', 'status' => ContractStatus::Draft]);
    app(ContractContext::class)->set($this->a);
    $this->by = builderStaff();
    $this->stored = fn (array $field): array => addBlueprintBlock('ordering', 'Types', [$field], $this->by)['data']['fields'][0];
});

describe('every type of the type grid', function () {
    it('is stored as the type it is, and money stays a number with cents', function (string $type) {
        $field = ($this->stored)(bpField('Thing', $type, $type === 'file' ? ['settings' => ['types' => ['pdf'], 'max_mb' => 5]] : ($type === 'relation' ? ['settings' => ['kind' => 'has_one', 'target' => 'Sites']] : ($type === 'component' ? ['settings' => ['target' => 'Sites']] : []))));

        expect($field['type'])->toBe($type)->and($field['key'])->toHaveLength(26);
    })->with(FieldSettings::TYPES);

    it('has no password type', function () {
        expect(FieldSettings::TYPES)->not->toContain('password')
            ->and(fn () => addBlueprintBlock('ordering', 'Types', [bpField('Secret', 'password')], $this->by))->toThrow(ValidationException::class);
    });

    it('lists the checkout types apart from the new ones', function () {
        expect(FieldSettings::CHECKOUT_TYPES)->toBe(['text', 'number', 'date', 'choice', 'yes_no'])
            ->and(array_values(array_diff(FieldSettings::TYPES, FieldSettings::CHECKOUT_TYPES)))->toEqualCanonicalizing(['long_text', 'email', 'phone', 'file', 'colour', 'relation', 'component']);
    });
});

describe('pick list settings', function () {
    it('keeps more-than-one and the way it is shown, only where they differ from the default', function () {
        $many = ($this->stored)(bpField('Sizes', 'choice', ['choices' => ['S', 'M'], 'settings' => ['multiple' => true, 'display' => 'checkboxes']]));
        $plain = ($this->stored)(bpField('Plain', 'choice', ['choices' => ['S'], 'settings' => ['multiple' => false, 'display' => 'dropdown']]));

        expect($many['settings'])->toBe(['multiple' => true, 'display' => 'checkboxes'])->and($plain)->not->toHaveKey('settings');
    });

    it('refuses a way of showing it that does not exist', function () {
        expect(fn () => ($this->stored)(bpField('Sizes', 'choice', ['choices' => ['S'], 'settings' => ['display' => 'carousel']])))->toThrow(ValidationException::class);
    });
});

describe('file upload settings', function () {
    it('keeps the accepted kinds, the size and more-than-one-file', function () {
        $field = ($this->stored)(bpField('Contract', 'file', ['settings' => ['types' => ['pdf', 'image'], 'max_mb' => 10, 'multiple' => true]]));

        expect($field['settings'])->toBe(['types' => ['pdf', 'image'], 'max_mb' => 10, 'multiple' => true])
            ->and(FieldSettings::extensions($field['settings']))->toBe(['pdf', 'jpg', 'jpeg', 'png', 'webp']);
    });

    it('offers a safe list only: never SVG, HTML, scripts or programs', function (string $kind) {
        expect(fn () => ($this->stored)(bpField('Upload', 'file', ['settings' => ['types' => [$kind], 'max_mb' => 5]])))->toThrow(ValidationException::class)
            ->and(array_keys(FieldSettings::FILE_TYPES))->not->toContain($kind)
            ->and(FieldSettings::extensions(['types' => array_keys(FieldSettings::FILE_TYPES)]))->not->toContain('svg')->not->toContain('html')->not->toContain('exe')->not->toContain('php')->not->toContain('js');
    })->with(['svg', 'html', 'exe', 'php', 'js', 'zip']);

    it('refuses a file field that accepts nothing', function () {
        expect(fn () => ($this->stored)(bpField('Upload', 'file', ['settings' => ['types' => [], 'max_mb' => 5]])))->toThrow(ContractRulesRefused::class, 'at least one kind');
    });

    it('caps the size at 10 MB and takes only 2, 5 or 10', function (int $size) {
        expect(fn () => ($this->stored)(bpField('Upload', 'file', ['settings' => ['types' => ['pdf'], 'max_mb' => $size]])))->toThrow(ValidationException::class);
    })->with([1, 7, 11, 50, 1024]);

    it('drops a setting that belongs to another type', function () {
        expect(($this->stored)(bpField('Name', 'text', ['settings' => ['types' => ['pdf'], 'max_mb' => 10]])))->not->toHaveKey('settings');
    });
});

describe('relation, component and long text', function () {
    it('needs a kind and a target for a relation', function () {
        expect(fn () => ($this->stored)(bpField('Site', 'relation', ['settings' => ['kind' => 'has_one']])))->toThrow(ContractRulesRefused::class, 'which component')
            ->and(fn () => ($this->stored)(bpField('Site', 'relation', ['settings' => ['kind' => 'owns', 'target' => 'Sites']])))->toThrow(ValidationException::class);

        expect(($this->stored)(bpField('Site', 'relation', ['settings' => ['kind' => 'many_to_many', 'target' => 'Sites']]))['settings'])->toBe(['kind' => 'many_to_many', 'target' => 'Sites']);
    });

    it('needs a target for a component field, and keeps repeatable', function () {
        expect(fn () => ($this->stored)(bpField('Address', 'component')))->toThrow(ContractRulesRefused::class, 'which component');
        expect(($this->stored)(bpField('Address', 'component', ['settings' => ['target' => 'Sites', 'repeatable' => true]]))['settings'])->toBe(['target' => 'Sites', 'repeatable' => true]);
    });

    it('limits long text to 5000 characters', function () {
        expect(($this->stored)(bpField('Notes', 'long_text', ['settings' => ['max_length' => 300]]))['settings'])->toBe(['max_length' => 300])
            ->and(fn () => ($this->stored)(bpField('Notes', 'long_text', ['settings' => ['max_length' => 5001]])))->toThrow(ValidationException::class);
    });
});

describe('advanced settings', function () {
    it('keeps Required, Unique and Private (staff only)', function () {
        $field = ($this->stored)(bpField('Code', 'text', ['required' => true, 'unique' => true, 'private' => true]));

        expect($field['required'])->toBeTrue()->and($field['unique'])->toBeTrue()->and($field['private'])->toBeTrue();
        expect(($this->stored)(bpField('Plain', 'text')))->not->toHaveKeys(['unique', 'private']);
    });

    it('refuses Unique on a type that cannot be unique', function (string $type) {
        $extra = $type === 'file' ? ['settings' => ['types' => ['pdf'], 'max_mb' => 5]] : [];

        expect(fn () => ($this->stored)(bpField('Thing', $type, ['unique' => true, ...$extra])))->toThrow(ContractRulesRefused::class, 'can’t be unique');
    })->with(['yes_no', 'file', 'long_text', 'colour']);
});

describe('checkout never meets a type it cannot ask', function () {
    it('leaves the new types, private fields and many-choice lists out of the checkout, and keeps the old ones', function () {
        $everything = [
            ['label' => 'Plain', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => ['order_form']],
            ['label' => 'Notes', 'type' => 'long_text', 'filled_by' => 'orderer', 'shows_on' => ['order_form']],
            ['label' => 'Email', 'type' => 'email', 'filled_by' => 'orderer', 'shows_on' => ['order_form']],
            ['label' => 'Phone', 'type' => 'phone', 'filled_by' => 'orderer', 'shows_on' => ['order_form']],
            ['label' => 'Upload', 'type' => 'file', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'settings' => ['types' => ['pdf'], 'max_mb' => 5]],
            ['label' => 'Colour', 'type' => 'colour', 'filled_by' => 'orderer', 'shows_on' => ['order_form']],
            ['label' => 'Link', 'type' => 'relation', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'settings' => ['kind' => 'has_one', 'target' => 'Sites']],
            ['label' => 'Group', 'type' => 'component', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'settings' => ['target' => 'Sites']],
            ['label' => 'Staff only', 'type' => 'text', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'private' => true],
            ['label' => 'Several', 'type' => 'choice', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'choices' => ['A', 'B'], 'settings' => ['multiple' => true]],
            ['label' => 'One', 'type' => 'choice', 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'choices' => ['A', 'B'], 'settings' => ['display' => 'buttons']],
            ['label' => 'Day', 'type' => 'date', 'filled_by' => 'orderer', 'shows_on' => ['order_form']],
        ];
        $version = publishSnapshotDirect(['ordering' => [], ...contractParts(), 'invoices' => [['type' => 'blueprint_block', 'data' => ['name' => 'All', 'icon' => 'tag', 'fields' => $everything]]]]);

        expect(array_column(ContractSnapshot::customFields($version->snapshot), 'label'))->toBe(['Plain', 'One', 'Day'])
            ->and(array_column(CheckoutFields::forOrderer($version), 'label'))->toBe(['Plain', 'One', 'Day'])
            ->and(array_keys(CheckoutFields::rules($version)))->toHaveCount(3);

        // The frozen copy still holds every field, with its settings.
        $frozen = collect($version->snapshot['parts']['invoices'])->firstWhere('type', 'blueprint_block')['data']['fields'];
        expect(array_column($frozen, 'label'))->toBe(array_column($everything, 'label'))
            ->and($frozen[4]['settings'])->toBe(['types' => ['pdf'], 'max_mb' => 5])
            ->and($frozen[8]['private'])->toBeTrue();
    });

    it('freezes a setting only in its own shape', function (array $field) {
        $parts = ['invoices' => [['type' => 'blueprint_block', 'data' => ['name' => 'X', 'icon' => 'tag', 'fields' => [['filled_by' => 'orderer', 'shows_on' => [], ...$field]]]]]];

        expect(fn () => ContractSnapshot::make($parts))->toThrow(ContractRulesRefused::class);
    })->with([
        'an unknown setting key' => [['label' => 'F', 'type' => 'file', 'settings' => ['types' => ['pdf'], 'max_mb' => 5, 'path' => '/etc']]],
        'a file kind that is not on the safe list' => [['label' => 'F', 'type' => 'file', 'settings' => ['types' => ['svg'], 'max_mb' => 5]]],
        'a file size over the cap' => [['label' => 'F', 'type' => 'file', 'settings' => ['types' => ['pdf'], 'max_mb' => 500]]],
        'a setting on a text field' => [['label' => 'F', 'type' => 'text', 'settings' => ['multiple' => true]]],
        'a type that does not exist' => [['label' => 'F', 'type' => 'password']],
    ]);
});
