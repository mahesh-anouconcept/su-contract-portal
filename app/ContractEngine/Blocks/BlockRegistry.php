<?php

namespace App\ContractEngine\Blocks;

use App\ContractEngine\Components\BuiltInFields;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\Enums\ContractPartName;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Every premade block, and the one place a part's list of blocks is checked and tidied:
 * - a part holds at most 20 blocks, and at most 30 own fields in all (custom fields and blueprint blocks together);
 * - only blocks that belong to the part are accepted, and a one-only block appears once;
 * - each block's own rules decide its data, and only the keys they name are kept;
 * - every block and custom field keeps a stable key (a ULID the server gives it, kept across
 *   saves). A key the browser sends that this part doesn't already have is refused.
 *
 * Adding a block: write its class, list it in BLOCKS.
 */
#[Singleton]
final class BlockRegistry
{
    public const MAX_BLOCKS_PER_PART = 20;

    public const MAX_FIELDS_PER_PART = 30;

    /** @var list<class-string<Block>> */
    private const BLOCKS = [
        ClientDetailsBlock::class, ContractDatesBlock::class, HelpContactBlock::class,
        StaffDetailsBlock::class, BranchesBlock::class, StructureLimitsBlock::class,
        AccessCeilingBlock::class,
        ProductsBlock::class, DecorationBlock::class,
        WhoCanOrderBlock::class, AllowanceBlock::class, ApprovalBlock::class,
        WhoPaysBlock::class,
        DeliveryBlock::class, FreightBlock::class,
        ReturnsBlock::class,
        InvoiceScheduleBlock::class,
    ];

    /** @var array<string, array<string, Block>>|null */
    private ?array $byPart = null;

    /**
     * The blocks a part offers, keyed by type, in picker order. The custom fields block and the blueprint block are last.
     *
     * @return array<string, Block>
     */
    public function forPart(ContractPartName $part): array
    {
        $this->byPart ??= $this->build();

        return $this->byPart[$part->value];
    }

    /**
     * What the old builder's picker offers: forPart() without the blueprint block, which only the
     * Blueprint screen adds.
     *
     * @return array<string, Block>
     */
    public function pickerFor(ContractPartName $part): array
    {
        return array_filter($this->forPart($part), fn (Block $block): bool => ! $block instanceof BlueprintBlock);
    }

    public function find(ContractPartName $part, string $type): Block
    {
        return $this->forPart($part)[$type] ?? throw new ContractRulesRefused('This part has a block the portal doesn’t know.');
    }

    /**
     * Checks a part's blocks as given and returns them tidy, ready to store.
     *
     * @param  mixed  $given  list of `{type, key?, data}`
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $existing  the part's blocks as stored now
     * @param  list<string>  $issued  keys the server minted a moment ago for new blocks and fields in this save (never a key the browser named)
     * @return list<array{type: string, key: string, data: array<string, mixed>}>
     *
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function normalise(ContractPartName $part, mixed $given, array $existing = [], array $issued = []): array
    {
        if (! is_array($given) || ! array_is_list($given)) {
            throw new ContractRulesRefused('The blocks in this part aren’t set up correctly.');
        }

        if (count($given) > self::MAX_BLOCKS_PER_PART) {
            throw new ContractRulesRefused('A part can hold at most '.self::MAX_BLOCKS_PER_PART.' blocks.');
        }

        $this->refuseRemovedRequired($part, $given, $existing);
        [$blockKeys, $rowKeys] = $this->knownKeys($existing);
        $minted = array_fill_keys($issued, true);
        $used = [];
        $types = [];
        $fieldCount = 0;
        $tidy = [];

        foreach ($given as $index => $block) {
            if (! is_array($block) || ! is_string($block['type'] ?? null) || ! is_array($block['data'] ?? [])) {
                throw new ContractRulesRefused('A block in this part isn’t set up correctly.');
            }

            $definition = $this->find($part, $block['type']);

            if ($definition->singleton() && isset($types[$definition->type()])) {
                throw new ContractRulesRefused("A part can have only one “{$definition->label()}” block.");
            }

            $types[$definition->type()] = true;

            $data = $this->validated($definition, $block['data'] ?? [], $index);

            // A field of the retired custom fields block may keep its key when it moves into a blueprint block of the same part.
            $known = ($rowKeys[$definition->type()] ?? []) + ($definition instanceof BlueprintBlock ? $rowKeys[ContractSnapshot::CUSTOM_FIELDS_BLOCK] ?? [] : []);

            foreach ($definition->keyedLists() as $list) {
                foreach ($data[$list] as $row => $item) {
                    $data[$list][$row]['key'] = $this->claim($item['key'] ?? null, $known + $minted, $used);
                }
            }

            if ($definition instanceof CustomFieldsBlock || $definition instanceof BlueprintBlock) {
                $fieldCount += count($data['fields']);
            }

            $tidy[] = ['type' => $definition->type(), 'key' => $this->claim($block['key'] ?? null, ($blockKeys[$definition->type()] ?? []) + $minted, $used), 'data' => $data];
        }

        if ($fieldCount > self::MAX_FIELDS_PER_PART) {
            throw new ContractRulesRefused('A part can hold at most '.self::MAX_FIELDS_PER_PART.' of your own fields.');
        }

        return $tidy;
    }

    /**
     * A required block that is already saved stays: a save that leaves it out is refused.
     *
     * @param  list<mixed>  $given
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $existing
     *
     * @throws ContractRulesRefused
     */
    private function refuseRemovedRequired(ContractPartName $part, array $given, array $existing): void
    {
        $kept = array_column(array_filter($given, 'is_array'), 'type');

        foreach (array_unique(array_column($existing, 'type')) as $type) {
            $definition = $this->forPart($part)[$type] ?? null;

            if ($definition?->isRequired() === true && ! in_array($type, $kept, true)) {
                throw new ContractRulesRefused("The “{$definition->label()}” block is required, so it can’t be removed.");
            }
        }
    }

    /**
     * What stops a part going live, in plain words. Empty when the part is complete.
     *
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $blocks
     * @return list<string>
     */
    public function missing(ContractPartName $part, array $blocks): array
    {
        if ($blocks === []) {
            return [$part->emptyReason()];
        }

        $missing = [];
        $present = array_column($blocks, 'type');

        foreach ($this->forPart($part) as $type => $definition) {
            if ($definition->required() && ! in_array($type, $present, true)) {
                $missing[] = "Add the “{$definition->label()}” block.";
            }
        }

        foreach ($blocks as $block) {
            $definition = $this->forPart($part)[$block['type']] ?? null;

            if ($definition !== null && ! $definition->isComplete($block['data'])) {
                $missing[] = 'Finish the “'.self::nameOf($definition, $block['data']).'” block.';
            }
        }

        // A built-in field this contract made required must have a value (a hidden one is never asked).
        foreach (BuiltInFields::missing($blocks) as $reason) {
            $missing[] = ucfirst($reason['text']).' in “'.$reason['group'].'”.';
        }

        return $missing;
    }

    /** A blueprint block is named by its own name in every message, never by its type. */
    private static function nameOf(Block $block, mixed $data): string
    {
        $name = $block instanceof BlueprintBlock && is_array($data) && is_string($data['name'] ?? null) ? trim($data['name']) : '';

        return $name !== '' ? $name : $block->label();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validated(Block $block, array $data, int $index): array
    {
        try {
            return $block->validate($data);
        } catch (ValidationException $invalid) {
            $messages = array_map(fn (string $message): string => self::nameOf($block, $data).": {$message}", array_merge(...array_values($invalid->errors())));

            throw ValidationException::withMessages(["blocks.{$index}" => $messages]);
        }
    }

    /**
     * A stored key is kept (once); none given means a new one; any other key is refused.
     *
     * @param  array<string, true>  $known
     * @param  array<string, string>  $used
     */
    private function claim(mixed $key, array $known, array &$used): string
    {
        if ($key === null || $key === '') {
            $key = (string) Str::ulid();
        } elseif (! is_string($key) || ! isset($known[$key])) {
            throw new ContractRulesRefused('This part holds a block or field the portal doesn’t know. Reload the page and try again.');
        }

        if (isset($used[$key])) {
            throw new ContractRulesRefused('Each block and field needs its own key.');
        }

        return $used[$key] = $key;
    }

    /**
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $blocks
     * @return array{0: array<string, array<string, true>>, 1: array<string, array<string, true>>} block keys by block type, and row keys by block type
     */
    private function knownKeys(array $blocks): array
    {
        $blockKeys = [];
        $rowKeys = [];

        foreach ($blocks as $block) {
            $blockKeys[$block['type']][$block['key']] = true;

            foreach ($block['data'] as $value) {
                foreach (is_array($value) ? $value : [] as $row) {
                    if (is_array($row) && is_string($row['key'] ?? null)) {
                        $rowKeys[$block['type']][$row['key']] = true;
                    }
                }
            }
        }

        return [$blockKeys, $rowKeys];
    }

    /** @return array<string, array<string, Block>> */
    private function build(): array
    {
        $byPart = [];

        foreach (ContractPartName::cases() as $part) {
            $byPart[$part->value] = [];
        }

        foreach (self::BLOCKS as $class) {
            $block = new $class;
            $byPart[$block->part()->value][$block->type()] = $block;
        }

        foreach (ContractPartName::cases() as $part) {
            $custom = new CustomFieldsBlock($part);
            $byPart[$part->value][$custom->type()] = $custom;
            $blueprint = new BlueprintBlock($part);
            $byPart[$part->value][$blueprint->type()] = $blueprint;
        }

        return $byPart;
    }
}
