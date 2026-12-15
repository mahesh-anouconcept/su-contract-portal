<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Forms\Components\TextInput;

/** Who the client is. The client's name is also kept on the contract, for the contracts list. */
final class ClientDetailsBlock extends Block
{
    public function type(): string
    {
        return 'client_details';
    }

    public function label(): string
    {
        return 'Client details';
    }

    public function description(): string
    {
        return 'Who the client is and who to contact. The name appears on the contracts list and on invoices.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::BasicInfo;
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
            'client_name' => self::text(120),
            'contact_name' => self::text(100, false),
            'contact_email' => ['nullable', 'email:rfc', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +()-]+$/'],
        ];
    }

    public function incompleteFields(array $data): array
    {
        return array_filter([
            'contact_name' => blank($data['contact_name'] ?? null) ? 'Add the main contact’s name.' : null,
            'contact_email' => blank($data['contact_email'] ?? null) ? 'Add the main contact’s email.' : null,
        ]);
    }

    public function fields(): array
    {
        return [
            TextInput::make('client_name')->label('Client name')->required()->maxLength(120)->helperText('The company’s legal name. Clients see this name.'),
            TextInput::make('contact_name')->label('Main contact')->maxLength(100),
            TextInput::make('contact_email')->label('Contact email')->email()->maxLength(150),
            TextInput::make('contact_phone')->label('Contact phone')->tel()->maxLength(30),
        ];
    }
}
