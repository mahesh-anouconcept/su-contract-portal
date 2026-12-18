<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\DatePicker;

/** When the contract ends (the start is the first version's date). With no end date the contract continues. */
final class ContractDatesBlock extends Block
{
    public function type(): string
    {
        return 'contract_dates';
    }

    public function label(): string
    {
        return 'Contract dates';
    }

    public function description(): string
    {
        return 'The last day of ordering. Leave it empty and the contract simply continues. The contract starts on the day its first version starts.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::BasicInfo;
    }

    public function singleton(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function attributes(): array
    {
        return ['ends_on' => 'end date'];
    }

    public function fields(): array
    {
        return [
            DatePicker::make('ends_on')->label('Last day of ordering')->native(false)->displayFormat('j M Y')->hintIcon('heroicon-o-information-circle', tooltip: 'Optional. Without an end date the contract continues until someone ends it. The contract starts on the day its first version starts. The date can’t be before the day a version starts, and it can’t move earlier than the newest version’s end date without the permission to end a contract and a fresh one-time code.'),
        ];
    }
}
