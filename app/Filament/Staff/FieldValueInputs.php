<?php

namespace App\Filament\Staff;

use App\ContractEngine\Blocks\BlueprintBlock;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;

/**
 * The input a value of a field people added is typed into (Task CF), by the field's type: the one place the contract's Details step and
 * a person's People record draw it. The screen only shows and collects; App\ContractEngine\Components\FieldValues checks what it sends.
 * Money is typed in dollars and sent as whole cents.
 */
final class FieldValueInputs
{
    /**
     * @param  array<string, mixed>  $field  a stored blueprint field
     */
    public static function make(array $field, bool $editable = true): Component
    {
        $name = (string) $field['key'];
        $label = (string) $field['label'];
        $choices = array_values((array) ($field['choices'] ?? []));
        $required = ($field['required'] ?? false) === true && $field['type'] !== 'yes_no';

        $input = match (true) {
            self::isMoney($field) => TextInput::make($name)->numeric()->minValue(0)->step('0.01')->prefix('$'),
            $field['type'] === 'number' => TextInput::make($name)->numeric(),
            $field['type'] === 'long_text' => Textarea::make($name)->rows(3)->maxLength(min(2000, (int) ($field['settings']['max_length'] ?? 2000))),
            $field['type'] === 'date' => DatePicker::make($name)->native(false)->displayFormat('d/m/Y')->format('Y-m-d'),
            $field['type'] === 'yes_no' => Toggle::make($name),
            $field['type'] === 'choice' => Select::make($name)->options(array_combine($choices, $choices))->multiple(($field['settings']['multiple'] ?? false) === true),
            $field['type'] === 'email' => TextInput::make($name)->email()->maxLength(200),
            $field['type'] === 'phone' => TextInput::make($name)->tel()->maxLength(30),
            $field['type'] === 'colour' => ColorPicker::make($name),
            default => TextInput::make($name)->maxLength(200),
        };

        return $input->label($label)->required($required)->disabled(! $editable);
    }

    /**
     * What the input holds for a stored value (money: dollars).
     *
     * @param  array<string, mixed>  $field
     */
    public static function state(array $field, mixed $stored): mixed
    {
        return match (true) {
            $stored === null => $field['type'] === 'yes_no' ? false : null,
            self::isMoney($field) => number_format(((int) $stored) / 100, 2, '.', ''),
            default => $stored,
        };
    }

    /**
     * What the screen sends for the input's state (money: whole cents). A value that is not a number is sent as it is, so it is refused.
     *
     * @param  array<string, mixed>  $field
     */
    public static function value(array $field, mixed $state): mixed
    {
        return self::isMoney($field) && is_numeric($state) ? (int) round(((float) $state) * 100) : $state;
    }

    /** @param  array<string, mixed>  $field */
    private static function isMoney(array $field): bool
    {
        return $field['type'] === 'number' && ($field['unit'] ?? null) === BlueprintBlock::MONEY_UNIT;
    }
}
