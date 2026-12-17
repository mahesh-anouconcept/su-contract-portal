<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use App\Enums\WhoOrders;
use App\ContractEngine\Components\ContractBoards;
use Filament\Schemas\Components\Text;
use Illuminate\Validation\Rule;

/**
 * How long an order can be changed after it is placed. Who orders (who_orders: people, others, both) is asked only in People and
 * places (StructureLimitsBlock); the publisher copies that answer into this block's who_orders in the version, which the order rules
 * read (OrderRules::whoOrders). A version frozen before that keeps the value it was published with.
 */
final class WhoCanOrderBlock extends Block
{
    public const OPTIONS = [
        'people' => 'People order for themselves',
        'others' => 'Admins order for other people',
        'both' => 'Both',
    ];

    public function type(): string
    {
        return 'who_can_order';
    }

    public function label(): string
    {
        return 'Who can order';
    }

    public function description(): string
    {
        return 'How long an order can be changed after it is placed.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::Ordering;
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
            'who_orders' => ['nullable', Rule::in([WhoOrders::People->value, WhoOrders::Others->value, WhoOrders::Both->value])],
            'order_edit_hours' => ['required', 'integer', 'min:0', 'max:720'],
        ];
    }

    /** The default change window (hours). It is not asked in Details: a contract keeps the value it has, or this one. */
    public const DEFAULT_EDIT_HOURS = 24;

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function completeHidden(array $values): array
    {
        if (! isset($values['order_edit_hours'])) {
            $stored = collect(app(ContractBoards::class)->stored()[$this->part()->value] ?? [])->firstWhere('type', $this->type());
            $values['order_edit_hours'] = $stored['data']['order_edit_hours'] ?? self::DEFAULT_EDIT_HOURS;
        }

        return $values;
    }

    public function fields(): array
    {
        return [
            Text::make('Who orders follows “Who signs in and orders?” in People and places.')->color('gray'),
        ];
    }
}
