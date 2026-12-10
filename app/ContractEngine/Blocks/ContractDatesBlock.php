<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\DatePicker;

/** When the contract starts and ends. With no end date the contract continues. */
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
        return 'When the contract starts and ends. Leave the end date empty and the contract simply continues.';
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
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after:starts_on'],
        ];
    }

    public function attributes(): array
    {
        return ['starts_on' => 'start date', 'ends_on' => 'end date'];
    }

    public function fields(): array
    {
        return [
            DatePicker::make('starts_on')->label('Starts on')->native(false)->displayFormat('j M Y')->timezone('Australia/Sydney'),
            DatePicker::make('ends_on')->label('Ends on')->native(false)->displayFormat('j M Y')->helperText('Optional. Without an end date the contract continues until someone ends it.'),
        ];
    }
}
