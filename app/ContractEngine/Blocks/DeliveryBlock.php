<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use App\Enums\DeliveryDestination;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Illuminate\Validation\Rule;

/**
 * Where this contract's orders can go. Task 12C's delivery rules read it, so its shape is fixed:
 * `destinations`, in order, the first being the default at checkout.
 * A person's own address is allowed when it is listed here (task 12D), never otherwise.
 */
final class DeliveryBlock extends Block
{
    public function type(): string
    {
        return 'delivery';
    }

    public function label(): string
    {
        return 'Delivery';
    }

    public function description(): string
    {
        return 'Where orders can go. A person’s own address (home delivery) is only offered if you tick it.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::Delivery;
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
            'destinations' => ['required', 'array', 'min:1', 'max:'.count(DeliveryDestination::cases())],
            'destinations.*' => ['string', Rule::in(array_keys(DeliveryDestination::options())), 'distinct'],
            'default_destination' => ['required', Rule::in(array_keys(DeliveryDestination::options()))],
        ];
    }

    public function attributes(): array
    {
        return ['destinations' => 'delivery places', 'default_destination' => 'default delivery place'];
    }

    /**
     * The default goes first, because the first destination is the default at checkout.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalise(array $data): array
    {
        if (! in_array($data['default_destination'], $data['destinations'], true)) {
            throw new ContractRulesRefused('The default delivery place must be one of the places you ticked.');
        }

        $others = array_values(array_diff($data['destinations'], [$data['default_destination']]));

        return ['destinations' => [$data['default_destination'], ...$others], 'default_destination' => $data['default_destination']];
    }

    public function fields(): array
    {
        return [
            CheckboxList::make('destinations')->label('Orders can go to')->options(DeliveryDestination::options())->required(),
            Select::make('default_destination')->label('Offered first at checkout')->options(DeliveryDestination::options())->required()
                ->helperText('Must be one of the places ticked above. People can still choose another.'),
        ];
    }
}
