<?php

namespace App\ContractEngine\Blocks;

use App\Auth\ClientPermissions;
use App\Enums\ContractPartName;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Validation\Rule;

/**
 * The most the client's own admins can do. Only task 4's client permission list is accepted, so
 * no catalogue, price or restore permission can ever be offered. It travels inside the
 * published version and applies when that version starts (ClientAccess reads it from the live version).
 */
final class AccessCeilingBlock extends Block
{
    public function type(): string
    {
        return 'access_ceiling';
    }

    public function label(): string
    {
        return 'Access ceiling';
    }

    public function description(): string
    {
        return 'The most the client’s admins can do. A client role can never go beyond what is ticked here.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::ClientAccess;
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
            'permissions' => ['required', 'array', 'min:1', 'max:'.count(ClientPermissions::all())],
            'permissions.*' => ['string', Rule::in(ClientPermissions::all()), 'distinct'],
        ];
    }

    public function isComplete(array $data): bool
    {
        return ($data['permissions'] ?? []) !== [];
    }

    public function fields(): array
    {
        return [
            CheckboxList::make('permissions')->label('Clients can')->options(ClientPermissions::LABELS)->required()->bulkToggleable()->columns(['md' => 2])
                ->helperText('Untick anything this client should never do. Catalogue and price changes are never offered: only Southern Uniforms changes those.'),
        ];
    }
}
