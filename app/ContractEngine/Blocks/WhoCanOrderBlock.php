<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use App\Enums\WhoOrders;
use Filament\Forms\Components\TextInput;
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

    public function fields(): array
    {
        return [
            TextInput::make('order_edit_hours')->label('Order can be changed for (hours)')->integer()->minValue(0)->maxValue(720)->default(24)->required()
                ->hintIcon('heroicon-o-information-circle', tooltip: 'After this, or once the order is dispatched, it can no longer be changed. 0 means never.'),
        ];
    }
}
