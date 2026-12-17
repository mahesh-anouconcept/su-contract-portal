<?php

namespace App\ContractEngine;

use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\FieldValues;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;

/**
 * Saves one part of the current contract. The only way the builder writes a part, so every save:
 * - is by active staff with MFA who hold "Update contracts" (re-read, not trusted from the page);
 * - runs in one transaction with the contract row locked, so a part and the contract columns it
 *   feeds (client name, end date) change together or not at all;
 * - is checked by the block registry (in ContractPart itself) and audited before and after;
 * - refused when the part changed since the screen loaded it (a stale token), so two people
 *   editing one tab never overwrite each other silently.
 * - leaves blueprint blocks alone unless the caller passes `blueprint: true` (only the Blueprint screen does), and checks
 *   the answers between blueprint cards (BlueprintConnections) across the whole contract, under the same lock;
 * - never takes a card's `component` or a field's `engine` from the caller (ComponentCatalogue::seal).
 * saveMany() is the one save for several parts at once (all or nothing).
 * The cached settings are cleared by ContractPart's own saved hook, after commit.
 */
final class ContractParts
{
    public const UPDATE_PERMISSION = 'Update:Contract';

    public function __construct(private readonly ContractContext $context, private readonly CanvasLayout $layout) {}

    /**
     * Every saved part of the current contract, keyed by part name.
     *
     * @return array<string, ContractPart>
     */
    public function all(): array
    {
        return ContractPart::query()->get()->keyBy(fn (ContractPart $part): string => $part->part->value)->all();
    }

    /**
     * Renames a contract (its address stays as it is). Audited by the model.
     */
    public function renameContract(int $contractId, string $name, Staff $by): Contract
    {
        StaffActor::require($by, self::UPDATE_PERMISSION);
        $contract = Contract::query()->findOrFail($contractId);
        $contract->name = $name;
        $contract->save();

        return $contract;
    }

    /**
     * What a part holds right now, as a short fingerprint. The builder keeps it from the moment it
     * fills a tab, and save() refuses if it has changed since.
     */
    public function token(ContractPartName $name): string
    {
        return self::tokenOf(ContractPart::query()->where('part', $name->value)->first());
    }

    /** One fingerprint for every part: what the publish dialog showed. */
    public function stateToken(): string
    {
        return sha1(implode('|', array_map(fn (ContractPartName $name): string => $this->token($name), ContractPartName::cases())));
    }

    private static function tokenOf(?ContractPart $part): string
    {
        return sha1((string) json_encode($part === null ? [] : $part->blocks));
    }

    /**
     * @param  mixed  $blocks  list of `{type, key?, data}`; keys the part doesn't hold are refused
     * @param  string  $loaded  token() of the part when the person's screen loaded it
     * @param  bool  $blueprint  false (the old page, set-up and the seeder): blueprint blocks in `$blocks` are ignored and the stored ones stay as they are
     *
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function save(ContractPartName $name, mixed $blocks, Staff $by, string $loaded, bool $blueprint = false): ContractPart
    {
        CanvasRefs::refuse($blocks);

        return DB::transaction(function () use ($name, $blocks, $by, $loaded, $blueprint): ContractPart {
            $contract = $this->lockContract($by);
            $part = ContractPart::query()->where('part', $name->value)->lockForWrite()->first();

            if (! hash_equals(self::tokenOf($part), $loaded)) {
                throw new ContractRulesRefused('Someone else changed this tab. Reload to see their changes.');
            }

            $blocks = $blueprint
                ? ComponentCatalogue::sync(ComponentCatalogue::seal($blocks, $part->blocks ?? []))
                : $this->keepStoredBlueprint($blocks, $part->blocks ?? []);

            // Answers first: removing a field that another uses is reported as that, not as an incomplete part. The tidy copy is only for the check.
            $stored = array_map(fn (ContractPart $saved): array => $saved->blocks, $this->all());
            BlueprintConnections::check([...$stored, $name->value => app(BlockRegistry::class)->normalise($name, $blocks, $part->blocks ?? [])], $stored);

            $part ??= new ContractPart;
            $part->forceFill(['part' => $name, 'blocks' => $blocks])->save();
            BlueprintConnections::check(array_map(fn (ContractPart $saved): array => $saved->blocks, $this->all()));

            if ($name === ContractPartName::BasicInfo) {
                $this->syncContract($contract, $part->blocks);
            }

            return $part;
        });
    }

    /**
     * Saves the values of the fields people added to one field group (a blueprint block), and nothing else: the block's fields and every
     * other block stay exactly as stored. Locks and checks like save(): permission, archived contract, stale token. The values are
     * checked per field type (FieldValues, strict, so a refusal names the field) and only fields whose value belongs on the contract are
     * kept: not built-in fields, not Staff details fields (those are filled in for each person), not fields the person ordering fills in.
     *
     * @param  array<string, mixed>  $values  field key => value, as the screen sent it
     * @param  string  $loaded  token() of the part when the person's screen loaded it
     *
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function saveValues(ContractPartName $name, string $blockKey, array $values, Staff $by, string $loaded): ContractPart
    {
        return DB::transaction(function () use ($name, $blockKey, $values, $by, $loaded): ContractPart {
            $this->lockContract($by);
            $part = ContractPart::query()->where('part', $name->value)->lockForWrite()->first();

            if (! hash_equals(self::tokenOf($part), $loaded)) {
                throw new ContractRulesRefused('Someone else changed this tab. Reload to see their changes.');
            }

            $blocks = $part->blocks ?? [];
            $at = null;

            foreach ($blocks as $index => $block) {
                if ($block['type'] === BlueprintBlock::TYPE && $block['key'] === $blockKey) {
                    $at = $index;
                }
            }

            if ($at === null) {
                throw new ContractRulesRefused('This field group is not on the contract any more. Reload to see it.');
            }

            $data = $blocks[$at]['data'];
            $perPerson = ($data['component'] ?? null) === FieldValues::PEOPLE_COMPONENT;
            $own = array_values(array_filter($data['fields'], fn (array $field): bool => FieldValues::home($field, $perPerson) === FieldValues::CONTRACT));
            $clean = FieldValues::clean($own, $values);

            $clean === [] ? ($blocks[$at]['data'] = array_diff_key($data, ['values' => 0])) : ($blocks[$at]['data']['values'] = $clean);
            $part->forceFill(['blocks' => $blocks])->save();

            return $part;
        });
    }

    /**
     * Saves several parts and the card positions together, all or nothing. A change to one part still goes through save().
     * Guided, storing derived cards, Like another contract and an Undo that spans parts use this:
     * - one transaction: the permission is re-read, the contract row is locked once, and each changed part is locked in reading order;
     * - every token is checked first, and one stale token refuses the whole save;
     * - new cards and fields carry `ref: "tmp:<n>"` and no key (CanvasRefs); under the lock they get their keys, and `from`, `vary_by`
     *   and the layout are rewritten to match, before anything is written;
     * - each part goes through the same seal, sync and registry checks as save(), the answers between cards are checked once on the final
     *   state of every part, and the layout entries are written last.
     * Audit rows are written inside the same transaction, so a refusal leaves none.
     *
     * @param  array<string, mixed>  $changes  part name => [blocks, token() the screen loaded for that part]; the shape is checked, as it comes from the screen
     * @param  array<mixed>  $layout  card key (or tmp ref) => {x, y}: the cards that moved or are new
     * @return array<string, ContractPart> the parts as saved
     *
     * @throws ContractRulesRefused
     * @throws ValidationException
     */
    public function saveMany(array $changes, array $layout, Staff $by): array
    {
        return DB::transaction(function () use ($changes, $layout, $by): array {
            $contract = $this->lockContract($by);
            $names = [];

            foreach (ContractPartName::cases() as $name) {
                if (array_key_exists($name->value, $changes)) {
                    $names[] = $name;
                }
            }

            if (count($names) !== count($changes)) {
                throw new ContractRulesRefused('This contract has a part the portal doesn’t know.');
            }

            $stored = [];

            foreach ($names as $name) {
                $stored[$name->value] = ContractPart::query()->where('part', $name->value)->lockForWrite()->first();
                $given = $changes[$name->value];

                if (! is_array($given) || ! array_key_exists(0, $given) || ! isset($given[1]) || ! is_string($given[1])) {
                    throw new ContractRulesRefused('A change to a part needs its blocks and the token the screen loaded.');
                }

                if (! hash_equals(self::tokenOf($stored[$name->value]), $given[1])) {
                    throw new ContractRulesRefused('Someone else changed this. Reload to see their change.');
                }
            }

            $before = array_map(fn (ContractPart $saved): array => $saved->blocks, $this->all());
            $map = [];
            $issued = [];
            $blocks = [];

            foreach ($names as $name) {
                $issued[$name->value] = [];
                $blocks[$name->value] = CanvasRefs::mint($changes[$name->value][0], $map, $issued[$name->value]);
            }

            $tidy = $before;

            foreach ($names as $name) {
                $blocks[$name->value] = ComponentCatalogue::sync(ComponentCatalogue::seal(CanvasRefs::rewrite($blocks[$name->value], $map), $stored[$name->value]->blocks ?? []));
                $tidy[$name->value] = app(BlockRegistry::class)->normalise($name, $blocks[$name->value], $stored[$name->value]->blocks ?? [], $issued[$name->value]);
            }

            BlueprintConnections::check($tidy, $before);
            $saved = [];

            foreach ($names as $name) {
                $part = $stored[$name->value] ?? new ContractPart;
                $part->issuedKeys = $issued[$name->value];
                $part->forceFill(['part' => $name, 'blocks' => $blocks[$name->value]])->save();
                $saved[$name->value] = $part;

                if ($name === ContractPartName::BasicInfo) {
                    $this->syncContract($contract, $part->blocks);
                }
            }

            BlueprintConnections::check(array_map(fn (ContractPart $part): array => $part->blocks, $this->all()));

            $entries = [];

            foreach ($layout as $key => $position) {
                $entries[(string) CanvasRefs::resolve((string) $key, $map)] = $position;
            }

            $this->layout->merge($entries, CanvasLayout::cardKeys());

            return $saved;
        });
    }

    /**
     * Fills a new draft with the parts of a starting point (Copy another contract, Start from a template), all or nothing, in one
     * transaction under the contract lock. The blocks come from the server's own copy of a contract's setup, never from the browser, so
     * their keys are kept as they are: the registry is told those keys are issued, and still checks every block, the required blocks and
     * the answers between field groups. Refused when the contract is not a draft. The card positions are written last.
     *
     * @param  array<string, list<array<string, mixed>>>  $parts  part name => blocks
     * @param  array<string, array{x: int, y: int}>  $layout  card key => position
     *
     * @throws ContractRulesRefused
     */
    public function startFrom(array $parts, array $layout, Staff $by): void
    {
        DB::transaction(function () use ($parts, $layout, $by): void {
            $contract = $this->lockContract($by);

            if ($contract->status !== ContractStatus::Draft) {
                throw new ContractRulesRefused('A starting point only fills a draft contract.');
            }

            foreach (ContractPartName::cases() as $name) {
                if (! array_key_exists($name->value, $parts)) {
                    continue;
                }

                $part = ContractPart::query()->where('part', $name->value)->lockForWrite()->first() ?? new ContractPart;
                $keys = [];
                array_walk_recursive($parts[$name->value], function (mixed $value, mixed $key) use (&$keys): void {
                    $key === 'key' && is_string($value) && $value !== '' && $keys[] = $value;
                });
                $part->issuedKeys = $keys;
                $part->forceFill(['part' => $name, 'blocks' => ComponentCatalogue::sync($parts[$name->value])])->save();

                if ($name === ContractPartName::BasicInfo) {
                    $this->syncContract($contract, $part->blocks);
                }
            }

            BlueprintConnections::check(array_map(fn (ContractPart $part): array => $part->blocks, $this->all()));
            $this->layout->merge($layout, CanvasLayout::cardKeys());
        });
    }

    /**
     * The permission re-read, then the contract row locked. Every write of a part starts here.
     *
     * @throws ContractRulesRefused
     */
    private function lockContract(Staff $by): Contract
    {
        StaffActor::require($by, self::UPDATE_PERMISSION);
        $contract = Contract::query()->whereKey($this->context->id())->lockForWrite()->firstOrFail();

        // An ended contract's draft can still be edited: staff extend it by publishing a version with a later end date (G2).
        if ($contract->status === ContractStatus::Archived) {
            throw new ContractRulesRefused('This contract is archived, so it can’t be changed.');
        }

        return $contract;
    }

    /**
     * The old save path: payload blueprint blocks are dropped, and each stored one goes back at its stored
     * index (or the end of the list). A limit that the hidden blocks cause is refused by name.
     *
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $stored
     *
     * @throws ContractRulesRefused
     */
    private function keepStoredBlueprint(mixed $given, array $stored): mixed
    {
        if (! is_array($given) || ! array_is_list($given)) {
            return $given;
        }

        $isBlueprint = fn (mixed $block): bool => is_array($block) && ($block['type'] ?? null) === BlueprintBlock::TYPE;
        $merged = array_values(array_filter($given, fn (mixed $block): bool => ! $isBlueprint($block)));
        $kept = array_filter($stored, $isBlueprint);

        foreach ($kept as $index => $block) {
            array_splice($merged, min($index, count($merged)), 0, [$block]);
        }

        if ($kept === []) {
            return $merged;
        }

        $counted = [BlueprintBlock::TYPE, ContractSnapshot::CUSTOM_FIELDS_BLOCK];
        $fields = array_sum(array_map(fn (mixed $block): int => is_array($block) && in_array($block['type'] ?? null, $counted, true) && is_array($block['data']['fields'] ?? null) ? count($block['data']['fields']) : 0, $merged));
        $names = implode(', ', array_map(fn (array $block): string => '“'.(string) $block['data']['name'].'”', $kept));

        if (count($merged) > BlockRegistry::MAX_BLOCKS_PER_PART) {
            throw new ContractRulesRefused("This part is full: it holds blueprint blocks the old page can’t show ({$names}). Remove another block first.");
        }

        if ($fields > BlockRegistry::MAX_FIELDS_PER_PART) {
            throw new ContractRulesRefused("This part has too many fields: the blueprint blocks the old page can’t show ({$names}) count towards the limit of ".BlockRegistry::MAX_FIELDS_PER_PART.'.');
        }

        return $merged;
    }

    /**
     * Basic info feeds the contract's client name. The dates stay in the draft until a version is published
     * (ContractDates reads them from the live version).
     *
     * @param  list<array{type: string, key: string, data: array<string, mixed>}>  $blocks
     */
    private function syncContract(Contract $contract, array $blocks): void
    {
        $data = array_column($blocks, 'data', 'type');

        $contract->forceFill([
            'client_name' => $data['client_details']['client_name'] ?? null,
        ])->save();
    }
}
