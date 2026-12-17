<?php

namespace App\ContractEngine\Blocks;

use App\Auth\ClientPermissions;
use App\Enums\ContractPartName;
use App\Enums\WhoOrders;
use Filament\Forms\Components\CheckboxList;
use Illuminate\Validation\Rule;

/**
 * The most the client's own admins can do. "Order for other people" is not ticked here: it follows "Who signs in and orders?" in People
 * and places (asked once, plan section 3), and the publisher sets it in the version (ContractPublisher::withWhoOrdersFromPeopleAndPlaces). Only task 4's client permission list is accepted, so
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

    /**
     * The permissions a person ticks here, with their labels: every client permission except ordering for others, which People and places decides.
     *
     * @return array<string, string>
     */
    public static function tickable(): array
    {
        return array_diff_key(ClientPermissions::LABELS, [ClientPermissions::ORDER_FOR_OTHERS => true]);
    }

    /**
     * The permissions with ordering for others set from the who_orders answer: allowed when admins order for others (others or both), never when
     * people only order for themselves. The rest stay as ticked.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public static function withOrderingFrom(array $permissions, ?string $whoOrders): array
    {
        $others = in_array($whoOrders, [WhoOrders::Others->value, WhoOrders::Both->value], true);
        $kept = array_values(array_diff($permissions, [ClientPermissions::ORDER_FOR_OTHERS]));

        return ClientPermissions::only($others ? [...$kept, ClientPermissions::ORDER_FOR_OTHERS] : $kept);
    }

    public function fields(): array
    {
        return [
            CheckboxList::make('permissions')->label('Clients can')->options(self::tickable())->required()->bulkToggleable()->columns(['md' => 2])
                ->helperText('Untick anything this client should never do. Catalogue and price changes are never offered: only Southern Uniforms changes those.'),
        ];
    }
}
