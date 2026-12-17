<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;

/**
 * Who the contract's people contact for help, shown in the shop's footer (ContractSnapshot::helpContact).
 * Optional: a contract without it shows "Contact your Southern Uniforms account manager". It needs an
 * email address or a phone number. The snapshot checks the same limits again, strictly, at publish.
 */
final class HelpContactBlock extends Block
{
    public function type(): string
    {
        return 'help_contact';
    }

    public function label(): string
    {
        return 'Help contact';
    }

    public function description(): string
    {
        return 'Who the people on this contract contact for help. It shows in the shop footer. Give an email address, a phone number, or both. Optional: without it people are told to contact their Southern Uniforms account manager.';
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
            'email' => ['nullable', 'email:rfc', 'max:120'],
            'phone' => ['nullable', 'regex:/^[0-9 +()-]{6,20}$/'],
            'hours' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:300'],
        ];
    }

    public function attributes(): array
    {
        return ['email' => 'help email', 'phone' => 'help phone number', 'hours' => 'opening hours', 'note' => 'note'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalise(array $data): array
    {
        return [
            'email' => filled($data['email'] ?? null) ? $data['email'] : null,
            'phone' => filled($data['phone'] ?? null) ? $data['phone'] : null,
            'hours' => filled($data['hours'] ?? null) ? $data['hours'] : null,
            'note' => filled($data['note'] ?? null) ? $data['note'] : null,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function check(array $data): void
    {
        if ($data['email'] === null && $data['phone'] === null) {
            throw new ContractRulesRefused('The help contact needs an email address or a phone number.');
        }
    }

    public function fields(): array
    {
        return [
            TextInput::make('email')->label('Help email')->email()->maxLength(120),
            TextInput::make('phone')->label('Help phone number')->tel()->maxLength(20)->hintIcon('heroicon-o-information-circle', tooltip: 'Digits, spaces, + ( ) and - only.'),
            TextInput::make('hours')->label('Opening hours')->maxLength(100)->hintIcon('heroicon-o-information-circle', tooltip: 'For example “Mon to Fri, 9 to 5”.'),
            Textarea::make('note')->label('Note')->maxLength(300)->rows(2),
        ];
    }
}
