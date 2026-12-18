<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\TextInput;

/** How the contract names its branches. The branches themselves are the contract's accounts. */
final class BranchesBlock extends Block
{
    public function type(): string
    {
        return 'branches';
    }

    public function label(): string
    {
        return 'Branches';
    }

    public function description(): string
    {
        return 'What the client calls its branches. The branches themselves are the contract’s accounts, set up from the account tree, so nothing is typed twice.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::PeopleAccounts;
    }

    public function singleton(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['label' => self::text(30)];
    }

    public function fields(): array
    {
        return [
            TextInput::make('label')->label('What do they call a branch?')->default('Branch')->required()->maxLength(30)->hintIcon('heroicon-o-information-circle', tooltip: 'For example Branch, Store or Site. Shown wherever people choose where they work.'),
        ];
    }
}
