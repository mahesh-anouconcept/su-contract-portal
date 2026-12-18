<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;

/** How long people have to return items, and the reasons they can give. Provisional until the returns task. */
final class ReturnsBlock extends Block
{
    public function type(): string
    {
        return 'returns';
    }

    public function label(): string
    {
        return 'Returns window and reasons';
    }

    public function description(): string
    {
        return 'How many days after delivery people can return items, and the reasons they choose from.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::Returns;
    }

    public function singleton(): bool
    {
        return true;
    }

    public function required(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'return_days' => ['required', 'integer', 'min:0', 'max:365'],
            'reasons' => ['required', 'array', 'min:1', 'max:20'],
            'reasons.*' => ['required', 'string', 'max:'.self::MAX_TEXT, 'distinct:ignore_case'],
        ];
    }

    public function fields(): array
    {
        return [
            TextInput::make('return_days')->label('Returns accepted for (days after delivery)')->integer()->minValue(0)->maxValue(365)->default(30)->required()->hintIcon('heroicon-o-information-circle', tooltip: 'Counted on the Sydney calendar. 0 means no returns.'),
            TagsInput::make('reasons')->label('Reasons people can give')->default(['Wrong size', 'Faulty item'])->required()->hintIcon('heroicon-o-information-circle', tooltip: 'Type one and press Enter. Faulty items can always be returned.'),
        ];
    }
}
