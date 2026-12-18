<?php

use App\ContractEngine\Components\FieldSettings;

it('lets a field people added change who fills it in, and puts an order-form field on the order form', function () {
    $field = ['key' => 'k', 'label' => 'Code', 'type' => 'text', 'filled_by' => 'client_admin', 'shows_on' => []];

    expect(FieldSettings::apply($field, ['filled_by' => 'southern_uniforms'])['filled_by'])->toBe('southern_uniforms')
        ->and(FieldSettings::apply($field, ['filled_by' => 'orderer']))->toMatchArray(['filled_by' => 'orderer', 'shows_on' => ['order_form']]);
});

it('never changes who fills in a built-in field, and ignores an unknown choice', function () {
    $builtIn = ['key' => 'k', 'label' => 'Department', 'type' => 'choice', 'filled_by' => 'client_admin', 'shows_on' => [], 'engine' => 'department'];
    $own = ['key' => 'k', 'label' => 'Code', 'type' => 'text', 'filled_by' => 'client_admin', 'shows_on' => []];

    expect(FieldSettings::apply($builtIn, ['filled_by' => 'orderer'])['filled_by'])->toBe('client_admin')
        ->and(FieldSettings::apply($own, ['filled_by' => 'someone'])['filled_by'])->toBe('client_admin');
});
