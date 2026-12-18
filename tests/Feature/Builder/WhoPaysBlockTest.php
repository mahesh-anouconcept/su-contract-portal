<?php

use App\ContractEngine\Blocks\BlockRegistry;
use App\Enums\ContractPartName;
use Filament\Forms\Components\Radio;
use Illuminate\Validation\ValidationException;

/*
 * Decisions 5 and 8 (B4a): the Who pays block explains the employer model, and a person-pays
 * contract needs no card answer (card is the only way to pay, so it is always allowed).
 */

beforeEach(function () {
    $this->block = app(BlockRegistry::class)->find(ContractPartName::Payments, 'who_pays');
});

it('keeps the card setting for the other models, and asks for it for an allowance contract', function () {
    expect($this->block->validate(['payer_model' => 'allowance', 'card_extras_allowed' => false])['card_extras_allowed'])->toBeFalse()
        ->and($this->block->validate(['payer_model' => 'employer', 'card_extras_allowed' => '1'])['card_extras_allowed'])->toBeTrue()
        ->and(fn () => $this->block->validate(['payer_model' => 'allowance']))->toThrow(ValidationException::class);
});

it('needs no card answer on a person-pays contract and always stores card as allowed', function () {
    expect($this->block->validate(['payer_model' => 'person'])['card_extras_allowed'])->toBeTrue()
        ->and($this->block->validate(['payer_model' => 'person', 'card_extras_allowed' => false])['card_extras_allowed'])->toBeTrue();
});

it('still refuses an unknown model', function () {
    expect(fn () => $this->block->validate(['payer_model' => 'union', 'card_extras_allowed' => true]))->toThrow(ValidationException::class);
});

it('explains, in the option’s (i) tooltip, that an employer contract uses the allowance first', function () {
    $radio = collect($this->block->fields())->first(fn ($field): bool => $field instanceof Radio);

    expect($radio->getDescriptions())->toBe([])
        ->and((string) $radio->getOptions()['employer'])->toContain('allowance first')->toContain('company pays');
});
