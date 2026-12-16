<?php

namespace App\ContractEngine\Blocks;

use App\Enums\ContractPartName;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A premade block of a contract part. One class per block: its key, label, plain description,
 * part, Filament form, server-side rules and completeness. Adding a block means adding a class
 * and listing it in BlockRegistry; nothing else changes.
 *
 * The rules are the whole truth: only keys they name survive (validate() returns nothing else),
 * strings lose control characters, and integers and booleans are cast to their real types.
 * Money is always integer cents.
 */
abstract class Block
{
    public const MAX_TEXT = 60;

    public const MAX_CENTS = 100_000_000;

    /** The stored type name, for example `who_pays`. Never changes once data exists. */
    abstract public function type(): string;

    abstract public function label(): string;

    /** One plain-language line: what the block does and why it is asked. */
    abstract public function description(): string;

    abstract public function part(): ContractPartName;

    /**
     * Laravel validation rules for the block's data, keyed by data key (`fields.*.label`).
     *
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    /**
     * The block's form, shown in the builder. Starts with the description.
     *
     * @return list<Component>
     */
    abstract public function fields(): array;

    /** At most one of this block per part? */
    public function singleton(): bool
    {
        return false;
    }

    /** The part cannot go live while a block of this type is missing. */
    public function required(): bool
    {
        return false;
    }

    /** Locked in the builder: once saved, the block can't be removed (the server refuses it too). The builder reads this. */
    final public function isRequired(): bool
    {
        return $this->required();
    }

    /**
     * Is the (already valid) data enough for the contract to go live?
     *
     * @param  array<string, mixed>  $data
     */
    public function isComplete(array $data): bool
    {
        return true;
    }

    /**
     * What is missing for the contract to go live, by data key: key => plain reason. Empty when
     * nothing is missing. Fields that may be empty in a draft but are needed to publish go here.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    public function incompleteFields(array $data): array
    {
        return [];
    }

    /**
     * One plain reason for each thing missing before the contract can go live.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    final public function incomplete(array $data): array
    {
        $fields = array_values($this->incompleteFields($data));

        if ($fields !== []) {
            return $fields;
        }

        return $this->isComplete($data) ? [] : ["Finish the “{$this->label()}” block."];
    }

    /**
     * Top-level lists whose rows each carry a stable `key` (a ULID the server gives them).
     *
     * @return list<string>
     */
    public function keyedLists(): array
    {
        return [];
    }

    /**
     * Plain names for error messages, keyed like the rules.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [];
    }

    /**
     * The form, with the description first.
     *
     * @return list<Component>
     */
    final public function schema(): array
    {
        return [Text::make($this->description())->color('gray'), ...$this->fields()];
    }

    /**
     * Cleans and checks the data, and returns only the keys the rules name.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    final public function validate(array $data): array
    {
        $valid = Validator::make(self::strip($data), $this->rules(), [], $this->attributes())->validate();

        $valid = $this->normalise($this->cast($valid, $this->rules()));
        $this->check($valid);

        return $valid;
    }

    /**
     * Fills in defaults and drops settings that don't apply to the chosen options.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalise(array $data): array
    {
        return $data;
    }

    /**
     * Checks that go beyond the rules, on data that already passed them (for example: does each
     * product belong to this contract?). Throws ContractRulesRefused.
     *
     * @param  array<string, mixed>  $data
     */
    public function check(array $data): void {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    final public static function strip(array $data): array
    {
        return array_map(fn (mixed $value): mixed => match (true) {
            is_string($value) => trim((string) preg_replace('/\p{Cc}/u', '', $value)),
            is_array($value) => self::strip($value),
            default => $value,
        }, $data);
    }

    /**
     * Integer and boolean rules turn their values into real integers and booleans, and empty
     * optional strings into null.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function cast(array $data, array $rules, string $path = ''): array
    {
        foreach ($data as $key => $value) {
            $here = $path === '' ? (string) $key : $path.'.'.$key;
            $pattern = preg_replace('/\.\d+(?=\.|$)/', '.*', $here) ?? $here;
            $rule = $rules[$pattern] ?? [];
            $rule = is_array($rule) ? $rule : explode('|', (string) $rule);

            if (is_array($value)) {
                $data[$key] = $this->cast($value, $rules, $here);
            } elseif (in_array('integer', $rule, true) && $value !== null && $value !== '') {
                $data[$key] = (int) $value;
            } elseif (in_array('boolean', $rule, true)) {
                $data[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            } elseif ($value === '' && in_array('nullable', $rule, true)) {
                $data[$key] = null;
            }
        }

        return $data;
    }

    /** @return list<string> */
    protected static function text(int $max = self::MAX_TEXT, bool $required = true): array
    {
        return [$required ? 'required' : 'nullable', 'string', 'max:'.$max];
    }

    /** @return list<string> */
    protected static function cents(bool $required = true): array
    {
        return [$required ? 'required' : 'nullable', 'integer', 'min:0', 'max:'.self::MAX_CENTS];
    }
}
