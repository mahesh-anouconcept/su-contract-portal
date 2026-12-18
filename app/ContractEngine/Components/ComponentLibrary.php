<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\StaffActor;
use App\Enums\ContractPartName;
use App\Models\LibraryBlock;
use App\Models\LibraryBlockVersion;
use Illuminate\Support\Facades\DB;
use Lunar\Admin\Models\Staff;

/**
 * The shared library of components, as the Contract builder's Components panel and component pages show it. One list:
 * - the ready-made components (ComponentCatalogue): their built-in fields are locked, and any field added to one is kept in a library
 *   block that names the component;
 * - the components people make (a library block of its own), in the "Shared" stage.
 * Every write needs "Manage:BlockLibrary" (re-read here), runs in one transaction with the library block locked, and saves a NEW
 * numbered version (a version never changes). The screen sends the version number it loaded, and a library block that has moved on is
 * refused. A library field holds names, types, settings and Required only: never choices, which belong to a client, so a pick list is
 * given its choices on the contract. A field's answers (`from`, `vary_by`) are kept by component and field NAME, as BlockLibrary does.
 * A change to the library never touches a contract: adding a component to a contract copies it (BlockLibrary::entry()).
 *
 * @phpstan-type Entry array{ref: string, kind: string, key: string, id: int|null, slug: string, name: string, stage: string, stageName: string, placeable: bool, count: int, version: int, renamable: bool, disabled: bool, fields: list<array<string, mixed>>}
 */
final class ComponentLibrary
{
    public const PERMISSION = 'Manage:BlockLibrary';

    public const KEEPS_NAME = 'Built-in field groups keep their name so every contract reads the same.';

    public const MAX_COMPONENTS = 200;

    public const MAX_FIELDS = 60;

    /**
     * Every component, in the order of the contract's stages, then by name.
     *
     * @return list<Entry>
     */
    public function all(): array
    {
        $blocks = LibraryBlock::query()->whereNull('retired_at')->orderBy('name')->get();
        $latest = $this->latestVersions($blocks->modelKeys());
        $extras = $blocks->filter(fn (LibraryBlock $block): bool => $block->component !== null)->keyBy('component');
        $entries = [];

        foreach (ComponentCatalogue::all() as $key => $definition) {
            $entries[] = $this->readyEntry($key, $definition, $extras->get($key), $latest);
        }

        foreach ($blocks->filter(fn (LibraryBlock $block): bool => $block->component === null) as $block) {
            $entries[] = $this->libraryEntry($block, $latest[$block->getKey()] ?? null);
        }

        // By stage, then ready-made components in the catalogue's order, then the library's own by name (the sort is stable).
        usort($entries, fn (array $a, array $b): int => [ComponentCatalogue::stageRank($a['stage']), $a['kind'] === 'ready' ? '' : mb_strtolower($a['name'])] <=> [ComponentCatalogue::stageRank($b['stage']), $b['kind'] === 'ready' ? '' : mb_strtolower($b['name'])]);

        return $entries;
    }

    /**
     * One component by its address: a ready-made component's key with hyphens, or a library component's slug.
     *
     * @return Entry|null
     */
    public function find(string $slug): ?array
    {
        foreach ($this->all() as $entry) {
            if ($entry['slug'] === $slug) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * The fields people added to a ready-made component in the library, as a new contract gets them (answers by name are left out).
     *
     * @return list<array<string, mixed>>
     */
    public function extras(string $key): array
    {
        $block = LibraryBlock::query()->where('component', $key)->whereNull('retired_at')->first();
        $version = $block === null ? null : LibraryBlockVersion::query()->where('library_block_id', $block->getKey())->orderByDesc('number')->first();
        $fields = [];

        foreach ($version->fields ?? [] as $field) {
            unset($field['from'], $field['vary_by']);
            $fields[] = [...$field, 'key' => null];
        }

        return $fields;
    }

    /** @return array<string, string> the name of every component, lower case => as written (for a relation or component field's target) */
    public function names(): array
    {
        $names = [];

        foreach ($this->all() as $entry) {
            $names[mb_strtolower($entry['name'])] = $entry['name'];
        }

        return $names;
    }

    /**
     * Would a new component of this name be allowed? Reads only: the permission, the name and the library's size.
     *
     * @return string the clean name
     *
     * @throws ContractRulesRefused
     */
    public function assertCanCreate(string $name, Staff $by): string
    {
        StaffActor::require($by, self::PERMISSION);
        $name = $this->cleanName($name);

        if (LibraryBlock::query()->count() >= self::MAX_COMPONENTS) {
            throw new ContractRulesRefused('The library holds at most '.self::MAX_COMPONENTS.' components.');
        }

        $this->assertNameFree($name, null);

        return $name;
    }

    /**
     * A new component of the library's own, with no fields yet.
     *
     * @throws ContractRulesRefused
     */
    public function create(string $name, Staff $by): LibraryBlock
    {
        $name = $this->assertCanCreate($name, $by);

        return DB::transaction(function () use ($name, $by): LibraryBlock {
            $this->assertCanCreate($name, $by);
            $block = new LibraryBlock(['name' => $name, 'icon' => 'tag', 'component' => null]);
            $block->save();
            (new LibraryBlockVersion(['library_block_id' => $block->getKey(), 'number' => 1, 'fields' => [], 'created_by' => $by->getKey()]))->save();

            return $block;
        });
    }

    /**
     * Renames a component of the library's own. A ready-made component keeps its name.
     *
     * @throws ContractRulesRefused
     */
    public function rename(string $slug, string $name, Staff $by): void
    {
        StaffActor::require($by, self::PERMISSION);
        $name = $this->cleanName($name);

        DB::transaction(function () use ($slug, $name, $by): void {
            $block = LibraryBlock::query()->where('slug', $slug)->whereNull('retired_at')->whereNull('component')->lockForWrite()->first()
                ?? throw new ContractRulesRefused(self::KEEPS_NAME);
            FieldGroupControls::assertLibraryEditable($block, $by);
            $this->assertNameFree($name, $block->getKey());
            $block->fill(['name' => $name])->save();
        });
    }

    /**
     * Adds a field to a component, or changes one: a new numbered version.
     *
     * @param  string|null  $fieldId  `x:<row>` of a field added to this component; null adds one
     * @param  array<string, mixed>  $input  `type`, `label`, `required`, `unique`, `private`, `settings`, `mode` (`from`, `same`, `vary`, `keep`), `source` ({component, field} names)
     *
     * @throws ContractRulesRefused
     */
    public function saveField(string $slug, ?string $fieldId, array $input, int $loaded, Staff $by): string
    {
        return $this->change($slug, $loaded, $by, function (array $fields, string $component) use ($fieldId, $input): array {
            $isNew = $fieldId === null || $fieldId === '';
            $row = $isNew ? null : $this->rowOf($fields, $fieldId);

            if ($isNew && count($fields) >= self::MAX_FIELDS) {
                throw new ContractRulesRefused('A component holds at most '.self::MAX_FIELDS.' fields.');
            }

            $type = (string) ($input['type'] ?? '');
            $field = $isNew ? $this->blank($type) : $fields[$row];
            $label = trim((string) ($input['label'] ?? ''));

            if ($label === '') {
                throw new ContractRulesRefused('Give the field a name.');
            }

            $field['label'] = $label;
            $field = FieldSettings::apply($field, $input);
            $field = $this->withAnswers($field, (string) ($input['mode'] ?? 'keep'), $input['source'] ?? null, $component);
            $isNew ? $fields[] = $field : $fields[$row] = $field;

            return [$fields, $label];
        });
    }

    /**
     * @throws ContractRulesRefused
     */
    public function removeField(string $slug, string $fieldId, int $loaded, Staff $by): string
    {
        return $this->change($slug, $loaded, $by, function (array $fields) use ($fieldId): array {
            $row = $this->rowOf($fields, $fieldId);
            $label = (string) $fields[$row]['label'];
            array_splice($fields, $row, 1);

            return [$fields, $label];
        });
    }

    /**
     * @param  list<string>  $ids  every `x:<row>` of the component, in the new order
     *
     * @throws ContractRulesRefused
     */
    public function reorderFields(string $slug, array $ids, int $loaded, Staff $by): void
    {
        $this->change($slug, $loaded, $by, function (array $fields) use ($ids): array {
            $rows = array_map(fn (string $id): int => $this->rowOf($fields, $id), $ids);

            if (count($rows) !== count($fields) || count(array_unique($rows)) !== count($fields)) {
                throw new ContractRulesRefused('That order isn’t this component’s fields. Reload and try again.');
            }

            return [array_map(fn (int $row): array => $fields[$row], $rows), ''];
        });
    }

    /**
     * One change to a component's own fields, as a new version. A ready-made component gets its library block the first time.
     *
     * @param  callable(list<array<string, mixed>>, string): array{0: list<array<string, mixed>>, 1: string}  $edit  the fields now, the component's name → the fields after, what was touched
     *
     * @throws ContractRulesRefused
     */
    private function change(string $slug, int $loaded, Staff $by, callable $edit): string
    {
        StaffActor::require($by, self::PERMISSION);

        return DB::transaction(function () use ($slug, $loaded, $by, $edit): string {
            $key = $this->readyKey($slug);
            $block = $key === null
                ? LibraryBlock::query()->where('slug', $slug)->whereNull('retired_at')->whereNull('component')->lockForWrite()->first()
                : LibraryBlock::query()->where('component', $key)->whereNull('retired_at')->lockForWrite()->first();

            if ($block === null && $key === null) {
                throw new ContractRulesRefused('That component isn’t in the library.');
            }

            if ($block === null) {
                $definition = ComponentCatalogue::find($key) ?? throw new ContractRulesRefused('That component isn’t in the library.');
                $block = new LibraryBlock(['name' => $definition['label'], 'icon' => $definition['icon'], 'component' => $key]);
                $block->save();
            }

            FieldGroupControls::assertLibraryEditable($block, $by);
            $current = LibraryBlockVersion::query()->where('library_block_id', $block->getKey())->orderByDesc('number')->first();

            if ((int) ($current->number ?? 0) !== $loaded) {
                throw new ContractRulesRefused('Someone else changed this component. Reload to see their change.');
            }

            [$fields, $touched] = $edit($current === null ? [] : $current->fields, $block->name);
            $fields = $this->validated($block->name, $fields);
            (new LibraryBlockVersion(['library_block_id' => $block->getKey(), 'number' => $loaded + 1, 'fields' => $fields, 'created_by' => $by->getKey()]))->save();

            return $touched;
        });
    }

    /**
     * The library row of a component by its address, locked for writing. A ready-made component gets its row the first time.
     *
     * @throws ContractRulesRefused
     */
    public function blockFor(string $slug): LibraryBlock
    {
        $key = $this->readyKey($slug);
        $block = $key === null
            ? LibraryBlock::query()->where('slug', $slug)->whereNull('retired_at')->whereNull('component')->lockForWrite()->first()
            : LibraryBlock::query()->where('component', $key)->whereNull('retired_at')->lockForWrite()->first();

        if ($block === null && $key !== null) {
            $definition = ComponentCatalogue::find($key) ?? throw new ContractRulesRefused('That component isn’t in the library.');
            $block = new LibraryBlock(['name' => $definition['label'], 'icon' => $definition['icon'], 'component' => $key]);
            $block->save();
        }

        return $block ?? throw new ContractRulesRefused('That component isn’t in the library.');
    }

    /**
     * Runs the fields through the blueprint block's own rules, so a library field is held to the same limits as a contract's. The answers
     * (by name) are set aside while the rules run, and put back.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private function validated(string $name, array $fields): array
    {
        $answers = [];
        $bare = [];

        foreach ($fields as $row => $field) {
            foreach (['from', 'vary_by'] as $answer) {
                if (isset($field[$answer])) {
                    $answers[$row][$answer] = $field[$answer];
                }

                unset($field[$answer]);
            }

            $bare[] = $field;
        }

        $block = new BlueprintBlock(ContractPartName::Ordering);
        $tidy = $block->validate(['name' => $name, 'icon' => 'tag', 'fields' => $bare])['fields'];

        foreach ($tidy as $row => $field) {
            unset($field['key']);
            $tidy[$row] = [...$field, ...($answers[$row] ?? [])];
        }

        return array_values($tidy);
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     *
     * @throws ContractRulesRefused
     */
    private function withAnswers(array $field, string $mode, mixed $source, string $own): array
    {
        $type = CanvasBoard::typeOf($field);

        if (! in_array($type, ['choice', 'number', 'money', 'yes_no'], true)) {
            return $field;
        }

        $answer = $type === 'choice' ? 'from' : 'vary_by';

        if ($mode === 'same' || $mode === 'type') {
            unset($field[$answer]);

            return $field;
        }

        if ($mode === 'from' || $mode === 'vary') {
            $component = is_array($source) ? trim((string) ($source['component'] ?? '')) : '';
            $name = is_array($source) ? trim((string) ($source['field'] ?? '')) : '';

            if (mb_strtolower($component) === mb_strtolower($own)) {
                throw new ContractRulesRefused('A field can’t take its answer from its own component. Pick a field of another component.');
            }

            foreach ($this->all() as $entry) {
                if (mb_strtolower($entry['name']) !== mb_strtolower($component)) {
                    continue;
                }

                foreach ($entry['fields'] as $candidate) {
                    if (mb_strtolower((string) $candidate['label']) === mb_strtolower($name) && ($candidate['type'] === 'choice' || ($candidate['list'] ?? false) === true)) {
                        $field[$answer] = ['component' => $entry['name'], 'field' => (string) $candidate['label']];

                        return $field;
                    }
                }
            }

            throw new ContractRulesRefused('Pick a pick list of another component in the library.');
        }

        return $field;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ContractRulesRefused
     */
    private function blank(string $type): array
    {
        if (! in_array($type, [...FieldSettings::TYPES, 'money'], true)) {
            throw new ContractRulesRefused('Pick one of the field types.');
        }

        return [
            'label' => '', 'type' => $type === 'money' ? 'number' : $type, 'required' => false, 'filled_by' => 'orderer', 'shows_on' => ['order_form'], 'choices' => [],
            ...($type === 'money' ? ['unit' => BlueprintBlock::MONEY_UNIT] : []),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     *
     * @throws ContractRulesRefused
     */
    private function rowOf(array $fields, string $id): int
    {
        if (preg_match('/^x:(\d{1,3})$/', $id, $found) !== 1 || ! isset($fields[(int) $found[1]])) {
            throw new ContractRulesRefused('That field isn’t on this component. A built-in field can’t be changed here.');
        }

        return (int) $found[1];
    }

    private function readyKey(string $slug): ?string
    {
        foreach (array_keys(ComponentCatalogue::all()) as $key) {
            if (str_replace('_', '-', $key) === $slug) {
                return $key;
            }
        }

        return null;
    }

    private function cleanName(string $name): string
    {
        $name = trim((string) preg_replace('/\p{Cc}/u', '', $name));

        if ($name === '' || mb_strlen($name) > 60) {
            throw new ContractRulesRefused('Give the component a name of up to 60 characters.');
        }

        return $name;
    }

    /**
     * @throws ContractRulesRefused
     */
    private function assertNameFree(string $name, ?int $except): void
    {
        $taken = array_map(fn (array $definition): string => mb_strtolower($definition['label']), ComponentCatalogue::all());
        $own = LibraryBlock::query()->whereNull('retired_at')->whereNull('component')->when($except !== null, fn ($query) => $query->whereKeyNot($except))->pluck('name')->map(fn (string $own): string => mb_strtolower($own))->all();

        if (in_array(mb_strtolower($name), [...$taken, ...$own], true)) {
            throw new ContractRulesRefused("A component called “{$name}” already exists.");
        }
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, LibraryBlockVersion>
     */
    private function latestVersions(array $ids): array
    {
        $latest = [];

        foreach (LibraryBlockVersion::query()->whereIn('library_block_id', $ids)->orderBy('number')->get() as $version) {
            $latest[$version->library_block_id] = $version;
        }

        return $latest;
    }

    /**
     * @param  array<string, mixed>  $definition
     * @param  array<int, LibraryBlockVersion>  $latest
     * @return Entry
     */
    private function readyEntry(string $key, array $definition, ?LibraryBlock $extra, array $latest): array
    {
        $fields = [];

        foreach ($definition['fields'] as $field) {
            if (($field['reserved'] ?? false) === true) {
                continue;
            }

            $fields[] = [
                'id' => 'b:'.$field['key'], 'label' => $field['label'], 'type' => isset($field['unit']) ? 'money' : $field['type'], 'builtIn' => true,
                'list' => ($field['list'] ?? false) === true, 'choices' => array_values($field['choices'] ?? []), 'settings' => (object) [],
                'required' => false, 'unique' => false, 'private' => false, 'from' => null, 'vary' => null,
                'links' => ComponentCatalogue::linkSentences($key, $field['key']),
            ];
        }

        $version = $extra === null ? null : ($latest[$extra->getKey()] ?? null);

        foreach ($version->fields ?? [] as $row => $field) {
            $fields[] = $this->libraryField($field, $row);
        }

        foreach ($definition['starter'] ?? [] as $starter) {
            $fields[] = ['id' => 'b:starter', 'label' => $starter['label'], 'type' => $starter['type'], 'builtIn' => true, 'list' => false, 'choices' => [], 'settings' => (object) [], 'required' => false, 'unique' => false, 'private' => false, 'from' => null, 'vary' => null];
        }

        return [
            'ref' => 'c:'.$key, 'kind' => 'ready', 'key' => $key, 'id' => null, 'slug' => str_replace('_', '-', $key), 'name' => $definition['label'],
            'stage' => $definition['stage'], 'stageName' => ComponentCatalogue::STAGES[$definition['stage']], 'placeable' => $definition['placeable'],
            'count' => count($fields), 'version' => (int) ($version->number ?? 0), 'renamable' => false, 'disabled' => $extra !== null && $extra->disabled, 'fields' => $fields,
        ];
    }

    /**
     * @return Entry
     */
    private function libraryEntry(LibraryBlock $block, ?LibraryBlockVersion $version): array
    {
        $fields = [];

        foreach ($version->fields ?? [] as $row => $field) {
            $fields[] = $this->libraryField($field, $row);
        }

        return [
            'ref' => 'l:'.$block->slug, 'kind' => 'library', 'key' => $block->slug, 'id' => $block->getKey(), 'slug' => $block->slug, 'name' => $block->name,
            'stage' => ComponentCatalogue::SHARED, 'stageName' => ComponentCatalogue::STAGES[ComponentCatalogue::SHARED], 'placeable' => true,
            'count' => count($fields), 'version' => (int) ($version->number ?? 0), 'renamable' => true, 'disabled' => $block->disabled, 'fields' => $fields,
        ];
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private function libraryField(array $field, int $row): array
    {
        return [
            'id' => 'x:'.$row, 'label' => (string) $field['label'], 'type' => CanvasBoard::typeOf($field), 'builtIn' => false, 'list' => false, 'choices' => [],
            'settings' => (object) ($field['settings'] ?? []), 'required' => ($field['required'] ?? false) === true, 'unique' => ($field['unique'] ?? false) === true,
            'private' => ($field['private'] ?? false) === true,
            'from' => isset($field['from']['component']) ? ['component' => $field['from']['component'], 'field' => $field['from']['field']] : null,
            'vary' => isset($field['vary_by']['component']) ? ['component' => $field['vary_by']['component'], 'field' => $field['vary_by']['field']] : null,
        ];
    }
}
