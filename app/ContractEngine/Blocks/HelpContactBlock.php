<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;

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
        return 'Who the people on this contract contact for help. It shows in the portal help menu and on the sign-in page. Use Southern Uniforms’ own help details, or give an email address, a phone number, or both.';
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
            'use_business_details' => ['sometimes', 'boolean'],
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
            // A block saved before this switch existed has its own contact, so it reads as "off".
            'use_business_details' => (bool) ($data['use_business_details'] ?? false),
        ];
    }

    /** @param  array<string, mixed>  $data */
    public function check(array $data): void
    {
        if (! $data['use_business_details'] && $data['email'] === null && $data['phone'] === null) {
            throw new ContractRulesRefused('The help contact needs an email address or a phone number.');
        }
    }

    public function fields(): array
    {
        return [
            Toggle::make('use_business_details')->label('Use Southern Uniforms’ help details')->default(true)->live()
                ->helperText('Taken from Business details. Turn off to enter a contact for this contract only.'),
            TextInput::make('email')->label('Help email')->email()->maxLength(120),
            TextInput::make('phone')->label('Help phone number')->tel()->maxLength(20)->helperText('Digits, spaces, + ( ) and - only.'),
            TextInput::make('hours')->label('Opening hours')->maxLength(100)->helperText('For example “Mon to Fri, 9 to 5”.'),
            Textarea::make('note')->label('Note in the help menu (optional)')->maxLength(300)->rows(2),
        ];
    }
}
