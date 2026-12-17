<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\ContractRulesRefused;
use App\Enums\ContractPartName;
use App\Filament\MoneyInput;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Illuminate\Validation\Rule;

/**
 * The contract's logos and decorations (embroidery or print), which products carry them and at
 * what price, the extra lead time, and the no-change-of-mind-returns rule.
 * The artwork is a reference only for now; the upload comes with task 18's audited media.
 */
final class DecorationBlock extends Block
{
    public const POSITIONS = ['left_chest' => 'Left chest', 'right_chest' => 'Right chest', 'back' => 'Back', 'sleeve' => 'Sleeve', 'other' => 'Other'];

    public const METHODS = ['embroidery' => 'Embroidery', 'print' => 'Print'];

    public const MAX_DECORATIONS = 20;

    public const MAX_APPLIES = 200;

    public const MAX_LEAD_DAYS = 60;

    public function type(): string
    {
        return 'decoration';
    }

    public function label(): string
    {
        return 'Embroidery and decoration';
    }

    public function description(): string
    {
        return 'The contract’s logos, which products carry them, what each costs and how much longer decorated items take. Faulty items can always be returned. Not active yet: checkout does not charge decoration, so prices can’t be published (leave them at 0.00). Charged decoration comes later.';
    }

    public function part(): ContractPartName
    {
        return ContractPartName::ProductsPrices;
    }

    public function singleton(): bool
    {
        return true;
    }

    public function keyedLists(): array
    {
        return ['decorations'];
    }

    public function rules(): array
    {
        return [
            'decorations' => ['required', 'array', 'min:1', 'max:'.self::MAX_DECORATIONS],
            'decorations.*.key' => ['nullable', 'string'],
            'decorations.*.name' => [...self::text(), 'distinct:ignore_case'],
            'decorations.*.position' => ['required', Rule::in(array_keys(self::POSITIONS))],
            'decorations.*.method' => ['required', Rule::in(array_keys(self::METHODS))],
            'decorations.*.artwork_ref' => self::text(100, false),
            'applies' => ['present', 'array', 'max:'.self::MAX_APPLIES],
            'applies.*.product_id' => ['required', 'integer', 'min:1'],
            'applies.*.decoration' => ['required', 'string', 'max:'.self::MAX_TEXT],
            'applies.*.mandatory' => ['required', 'boolean'],
            'applies.*.price_cents' => self::cents(),
            'lead_time_days' => ['required', 'integer', 'min:0', 'max:'.self::MAX_LEAD_DAYS],
            'no_change_of_mind_returns' => ['required', 'boolean'],
            'employer_always_pays' => ['required', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['lead_time_days' => 'extra lead time', 'applies.*.price_cents' => 'decoration price', 'decorations.*.name' => 'decoration name'];
    }

    /**
     * Beyond the rules: products must be this contract's, decorations must exist in the list, and
     * a decoration is priced once per product.
     *
     * @param  array<string, mixed>  $data
     */
    public function check(array $data): void
    {
        $names = array_map(fn (array $decoration): string => mb_strtolower($decoration['name']), $data['decorations']);
        $seen = [];

        foreach ($data['applies'] as $row) {
            $pair = $row['product_id'].'|'.mb_strtolower($row['decoration']);

            if (! in_array(mb_strtolower($row['decoration']), $names, true)) {
                throw new ContractRulesRefused("The decoration “{$row['decoration']}” on a product isn’t in your list of decorations.");
            }

            if (isset($seen[$pair])) {
                throw new ContractRulesRefused('A decoration can be priced only once for each product.');
            }

            $seen[$pair] = true;
        }

        if (! app(ContractProductOptions::class)->containsAll(array_column($data['applies'], 'product_id'))) {
            throw new ContractRulesRefused('Decoration can only be set for products in this contract.');
        }
    }

    public function fields(): array
    {
        return [
            Repeater::make('decorations')->label('Logos and decorations')->schema([
                Hidden::make('key'),
                TextInput::make('name')->label('Name')->required()->maxLength(self::MAX_TEXT)->hintIcon('heroicon-o-information-circle', tooltip: 'For example “Company logo”.'),
                Select::make('position')->label('Position')->options(self::POSITIONS)->required(),
                Select::make('method')->label('Method')->options(self::METHODS)->required(),
                TextInput::make('artwork_ref')->label('Artwork reference')->maxLength(100)->hintIcon('heroicon-o-information-circle', tooltip: 'The artwork file name or code. Uploading the file arrives with the media library.'),
            ])->columns(2)->defaultItems(1)->maxItems(self::MAX_DECORATIONS)->addActionLabel('Add a logo or decoration')->itemLabel(fn (array $state): ?string => $state['name'] ?? null)->collapsible(),
            Repeater::make('applies')->label('Which products carry which decoration')->schema([
                Select::make('product_id')->label('Product')->options(fn (): array => app(ContractProductOptions::class)->options())->searchable()->required(),
                TextInput::make('decoration')->label('Decoration name')->required()->maxLength(self::MAX_TEXT)->hintIcon('heroicon-o-information-circle', tooltip: 'Type the name exactly as listed above.'),
                Toggle::make('mandatory')->label('Always applied')->hintIcon('heroicon-o-information-circle', tooltip: 'Off means the person may choose it.')->default(true),
                MoneyInput::make('price_cents')->label('Price per item')->default(0)->required()->hintIcon('heroicon-o-information-circle', tooltip: '0.00 when it is included in the item price.'),
            ])->columns(2)->defaultItems(0)->maxItems(self::MAX_APPLIES)->addActionLabel('Add a product')->collapsible(),
            TextInput::make('lead_time_days')->label('Extra lead time (business days)')->integer()->minValue(0)->maxValue(self::MAX_LEAD_DAYS)->default(0)->required()->hintIcon('heroicon-o-information-circle', tooltip: 'Added to the delivery time of decorated items. Counted on the Sydney calendar.'),
            Toggle::make('no_change_of_mind_returns')->label('Decorated items can’t be returned for a change of mind')->default(true)->hintIcon('heroicon-o-information-circle', tooltip: 'On by default, because decorated items can’t be resold. Faulty items can always be returned.'),
            Toggle::make('employer_always_pays')->label('The employer always pays for decoration')->default(false)->hintIcon('heroicon-o-information-circle', tooltip: 'Off means decoration follows the “Who pays” block.'),
        ];
    }
}
