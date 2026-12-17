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

    /**
     * Ticks are kept as a plain list, whatever keys the browser's checkboxes sent, and without repeats.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalise(array $data): array
    {
        $data['permissions'] = array_values(array_unique((array) ($data['permissions'] ?? [])));

        return $data;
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

    public const TIPS = [
        ClientPermissions::ORDER_OWN => 'People can place orders for themselves. Without it they can only look.',
        ClientPermissions::VIEW_ORDERS => 'Managers can open the orders of the people in their team.',
        ClientPermissions::APPROVE_ORDERS => 'Managers can see their team’s orders that wait for approval. Only the main admin decides them.',
        ClientPermissions::VIEW_PEOPLE => 'Managers can see the people in their team and their details.',
        ClientPermissions::INVITE_PEOPLE => 'Managers can invite new people and send an invitation again.',
        ClientPermissions::ASSIGN_ROLES => 'Managers can change what a person in their team is allowed to do.',
        ClientPermissions::DEACTIVATE_PEOPLE => 'Managers can stop a person signing in, and let them back in later. Nothing is deleted.',
        ClientPermissions::MANAGE_ADDRESSES => 'Managers can add and change the delivery addresses of their team.',
        ClientPermissions::VIEW_ALLOWANCES => 'Managers can see how much allowance their team has left.',
        ClientPermissions::REQUEST_ALLOWANCES => 'Managers can ask Southern Uniforms to change an allowance. Southern Uniforms decides.',
        ClientPermissions::VIEW_REPORTS => 'Managers can see reports about their team’s orders.',
        ClientPermissions::VIEW_ACTIVITY => 'Managers can see the history of changes made in their team.',
        ClientPermissions::VIEW_INVOICES => 'Managers can see and download this contract’s invoices.',
        ClientPermissions::REQUEST_RETURNS => 'Managers can ask to return items on their team’s orders.',
    ];

    public function fields(): array
    {
        return [
            CheckboxList::make('permissions')->label('Clients can')->options(OptionHints::options(self::tickable(), self::TIPS))->allowHtml()->required()->bulkToggleable()->columns(['md' => 2])
                ->hintIcon('heroicon-o-information-circle', tooltip: 'Untick anything this client should never do. Catalogue and price changes are never offered: only Southern Uniforms changes those.'),
        ];
    }
}
