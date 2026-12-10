<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\ContractRulesRefused;
use App\Enums\CheckoutFieldType;
use App\Enums\ContractPartName;
use App\Enums\FieldFilledBy;
use App\Enums\FieldShowsOn;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Illuminate\Validation\Rule;

/**
 * "Add your own fields", available in every part: for example a cost centre on Invoices. Task
 * 12C's checkout fields read the `fields` shape. Labels and choices are plain text (limited and
 * stripped), always shown escaped. The 30-fields-per-part limit is checked by BlockRegistry.
 */
final class CustomFieldsBlock extends Block
{
    public const MAX_FIELDS = 30;

    public const MAX_CHOICES = 50;

    public function __construct(private readonly ContractPartName $in) {}

    public function type(): string
    {
        return 'custom_fields';
    }

    public function label(): string
    {
        return 'Add your own fields';
    }

    public function description(): string
    {
        return 'Extra details this contract needs, such as a cost centre. Say who fills each in and where it shows.';
    }

    public function part(): ContractPartName
    {
        return $this->in;
    }

    public function keyedLists(): array
    {
        return ['fields'];
    }

    public function isComplete(array $data): bool
    {
        return ($data['fields'] ?? []) !== [];
    }

    public function rules(): array
    {
        return [
            'fields' => ['present', 'array', 'max:'.self::MAX_FIELDS],
            'fields.*.key' => ['nullable', 'string'],
            'fields.*.label' => self::text(),
            'fields.*.type' => ['required', Rule::in(array_keys(CheckoutFieldType::options()))],
            'fields.*.filled_by' => ['required', Rule::in(array_keys(FieldFilledBy::options()))],
            'fields.*.shows_on' => ['nullable', 'array', 'max:'.count(FieldShowsOn::cases())],
            'fields.*.shows_on.*' => ['string', Rule::in(array_keys(FieldShowsOn::options()))],
            'fields.*.required' => ['nullable', 'boolean'],
            'fields.*.choices' => ['nullable', 'array', 'max:'.self::MAX_CHOICES],
            'fields.*.choices.*' => ['required', 'string', 'max:'.self::MAX_TEXT, 'distinct:ignore_case'],
        ];
    }

    public function attributes(): array
    {
        return ['fields.*.label' => 'label', 'fields.*.type' => 'type', 'fields.*.filled_by' => 'who fills it in'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalise(array $data): array
    {
        $fields = [];

        foreach ($data['fields'] as $field) {
            $fields[] = [
                'key' => $field['key'] ?? null,
                'label' => $field['label'],
                'type' => $field['type'],
                'filled_by' => $field['filled_by'],
                'shows_on' => array_values(array_unique($field['shows_on'] ?? [])),
                'required' => (bool) ($field['required'] ?? false),
                'choices' => $field['type'] === CheckoutFieldType::Choice->value ? array_values($field['choices'] ?? []) : [],
            ];
        }

        return ['fields' => $fields];
    }

    /** @param  array<string, mixed>  $data */
    public function check(array $data): void
    {
        foreach ($data['fields'] as $field) {
            if ($field['type'] === CheckoutFieldType::Choice->value && $field['choices'] === []) {
                throw new ContractRulesRefused("The field “{$field['label']}” needs at least one choice.");
            }
        }
    }

    public function fields(): array
    {
        return [
            Repeater::make('fields')->hiddenLabel()->schema([
                Hidden::make('key'),
                TextInput::make('label')->label('Label')->required()->maxLength(self::MAX_TEXT)->helperText('What people see, for example “Cost centre”.'),
                Select::make('type')->label('Type')->options(CheckoutFieldType::options())->required()->live(),
                Select::make('filled_by')->label('Who fills it in')->options(FieldFilledBy::options())->required()->helperText('Only “the person ordering” sees it at checkout. The client admin option is stored until a client screen exists.'),
                CheckboxList::make('shows_on')->label('Where it shows')->options(FieldShowsOn::options())->columns(3),
                Toggle::make('required')->label('Required'),
                TagsInput::make('choices')->label('Choices')->visible(fn ($get): bool => $get('type') === CheckoutFieldType::Choice->value)->helperText('Type one and press Enter.'),
            ])->columns(2)->defaultItems(1)->maxItems(self::MAX_FIELDS)->addActionLabel('Add a field')->itemLabel(fn (array $state): ?string => $state['label'] ?? null)->collapsible(),
        ];
    }
}
