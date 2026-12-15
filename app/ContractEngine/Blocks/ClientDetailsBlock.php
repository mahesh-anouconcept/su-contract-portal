<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use App\Invoicing\BusinessDetailsStore;
use Closure;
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
        return 'The client’s legal name, ABN and main contact. Shown on invoices and in the portal.';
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
            'abn' => ['nullable', 'string', 'max:20', self::abnRule(...)],
            'contact_name' => self::text(100, false),
            'contact_email' => ['nullable', 'email:rfc', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +()-]+$/'],
        ];
    }

    public function incompleteFields(array $data): array
    {
        return array_filter([
            'abn' => blank($data['abn'] ?? null) ? 'Add the client’s ABN.' : null,
            'contact_name' => blank($data['contact_name'] ?? null) ? 'Add the main contact’s name.' : null,
            'contact_email' => blank($data['contact_email'] ?? null) ? 'Add the main contact’s email.' : null,
        ]);
    }

    /** Spaces are allowed; the ABN has 11 digits and passes the ATO checksum. */
    private static function abnRule(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = preg_replace('/\s+/', '', (string) $value);

        if (preg_match('/^\d+$/', $digits) !== 1) {
            $fail('An ABN has only digits and spaces.');
        } elseif (strlen($digits) !== 11) {
            $fail('An ABN has 11 digits. You typed '.strlen($digits).'.');
        } elseif (! BusinessDetailsStore::validAbn($digits)) {
            $fail('That ABN does not pass the check. Look at the digits again.');
        }
    }

    public function fields(): array
    {
        return [
            TextInput::make('client_name')->label('Legal name')->required()->maxLength(120)->placeholder('Legal name')->helperText('Clients see this name.'),
            TextInput::make('abn')->label('ABN')->maxLength(20)->placeholder('11 digits')->helperText('Required before you publish.'),
            TextInput::make('contact_name')->label('Contact name')->maxLength(100)->placeholder('Full name')->helperText('Required before you publish.'),
            TextInput::make('contact_email')->label('Contact email')->email()->maxLength(150)->placeholder('name@client.com.au')->helperText('Required. The default invoice recipient.'),
            TextInput::make('contact_phone')->label('Contact phone')->tel()->maxLength(30)->placeholder('Optional')->helperText('Optional'),
        ];
    }
}
