<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Auth\ClientPermissions;
use App\ContractEngine\Blocks\AccessCeilingBlock;
use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Blocks\ContractDatesBlock;
use App\ContractEngine\Blocks\CustomFieldsBlock;
use App\ContractEngine\Blocks\InvoiceScheduleBlock;
use App\ContractEngine\Blocks\ProductsBlock;
use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\ContractEngine\Components\BuiltInFields;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\FieldSettings;
use App\ContractEngine\Components\FieldValues;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Filament\Outcome;
use App\Filament\Staff\BuiltInFieldInputs;
use App\Filament\Staff\FieldValueInputs;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractCatalogue;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\People\PersonFieldValues;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Icon;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The Details tab of the contract page: the contract's own values, one white card for each field group of the Structure tab, in the same
 * order and under the same name. Each card is the engine block that field group is bound to, with its own Save button. A save goes through
 * ContractParts::save() (the old page's path): it locks, checks the stale token and the person's permission, has the block registry
 * validate the data, and audits. The form only shows and collects; nothing it sends is trusted. The host uses EditsContractBoard
 * (`contractId`, `loaded`, `staff()`, `enterContract()`), has `board()` and `permits()`.
 */
trait EditsContractDetails
{
    /** How many people the Staff details step lists for per-person fields. */
    private const PEOPLE_ROWS = 100;

    /** @var array<string, mixed>|null the form state: one entry for each block type, its values */
    public ?array $data = [];

    public function form(Schema $schema): Schema
    {
        $canEdit = self::permits(ContractParts::UPDATE_PERMISSION);
        $sections = [];
        $open = $this->tab === ContractBlueprint::DETAILS && $this->contractId !== 0;
        $open && $this->enterContract(); // Filament builds the form before mount and hydrate have run

        $step = $open ? $this->currentDetailStep() : null;

        $builtIn = $step === null ? [] : BuiltInFields::forContract();

        foreach ($step === null ? [] : $step['entries'] as $entry) {
            $block = $entry['block'];
            $type = $entry['type'];
            $fields = $block->fields();
            BuiltInFieldInputs::apply($fields, ComponentCatalogue::forBlockType($type), $builtIn);

            $sections[] = Section::make($entry['title'])
                ->id('details-'.$type)
                ->afterHeader(Icon::make(Heroicon::OutlinedInformationCircle)->tooltip($block->description()))
                ->statePath($type)
                ->schema([
                    ...($block instanceof ContractDatesBlock ? [$this->startLine()] : []),
                    ...$fields,
                    ...($block instanceof AccessCeilingBlock ? [$this->orderingForOthersLine()] : []),
                    ...($block instanceof ProductsBlock ? [$this->catalogueLink()] : []),
                ])
                ->disabled(! $canEdit);
        }

        foreach ($step === null ? [] : $step['added'] as $group) {
            $sections[] = $this->addedFieldsSection($group, $canEdit);
        }

        return $schema->statePath('data')->components($sections);
    }

    /** Fills the form from what is stored now. */
    protected function fillDetails(): void
    {
        $stored = $this->storedBlocks();
        $state = [];

        foreach ($this->detailEntries() as $entry) {
            $state[$entry['type']] = $stored[$entry['type']]['data'] ?? [];
        }

        // An invoice schedule saved before "Send invoices to" existed shows the choice its values already make.
        if (isset($stored['invoice_schedule']) && ! isset($state['invoice_schedule']['recipient_mode']) && isset($state['invoice_schedule'])) {
            $state['invoice_schedule']['recipient_mode'] = InvoiceScheduleBlock::modeOf($state['invoice_schedule'], (array) ($stored['client_details']['data'] ?? []));
        }

        foreach ($this->detailSteps() as $step) {
            foreach ($step['added'] as $group) {
                $state['values'][$group['card']] = $this->valueState($group);
            }
        }

        $this->getSchema('form')?->fill($state);
    }

    /**
     * Saves one card. The block is put back among the part's stored blocks and the whole part is saved through the engine, which
     * checks everything again. The form sends only the values; the type and the key come from here.
     */
    public function saveDetails(string $type): void
    {
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
        $this->enterContract();
        $entry = collect($this->detailEntries())->firstWhere('type', $type);
        abort_if($entry === null || $entry['block']->rules() === [], 404);

        $this->resetErrorBag();
        Outcome::run(fn () => $this->storeCard($entry), "{$entry['title']} saved");
    }

    /**
     * "Save and continue": stores every card of the open step, in order, and opens the next step. The first refusal stops it, shows
     * its reason and keeps the step open; the cards saved before it stay saved. The values of the fields people added come last, after
     * the engine card.
     */
    public function saveStep(): void
    {
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
        $this->enterContract();
        $step = $this->currentDetailStep();
        abort_if($step === null, 404);

        $this->resetErrorBag();
        $editable = array_filter($step['entries'], fn (array $entry): bool => $entry['block']->rules() !== []);
        $saved = Outcome::run(function () use ($editable, $step): void {
            foreach ($editable as $entry) {
                $this->storeCard($entry);
            }

            foreach ($step['added'] as $group) {
                $group['editable'] === [] || $this->storeValues($group);
                $group['person'] === [] || $this->storePeople($group);
            }
        }, "{$step['label']} saved");

        $next = $saved ? $this->nextStepUrl() : null;

        if ($next !== null) {
            $this->redirect($next);
        }
    }

    /**
     * Stores one card. The block is put back among the part's stored blocks and the whole part is saved through the engine, which
     * checks everything again. The form sends only the values; the type and the key come from here.
     *
     * @param  array{type: string, part: ContractPartName, title: string, block: Block, stage: string}  $entry
     */
    private function storeCard(array $entry): void
    {
        $type = $entry['type'];
        $part = $entry['part'];
        $values = $entry['block']->completeHidden((array) ($this->getSchema('form')?->getRawState()[$type] ?? []));
        $given = [];
        $found = false;

        foreach ($this->storedParts()[$part->value] ?? [] as $block) {
            if ($block['type'] === BlueprintBlock::TYPE) {
                continue;
            }

            if ($block['type'] === $type) {
                $block['data'] = self::relist($values);
                $found = true;
            }

            $given[] = $block;
        }

        if (! $found) {
            $given[] = ['type' => $type, 'key' => null, 'data' => self::relist($values)];
        }

        $parts = app(ContractParts::class);

        try {
            // The block's own rules first, so each message lands on its field. The engine checks the same rules again when it saves.
            $entry['block']->validate(self::relist($values));
            $parts->save($part, $given, $this->staff(), $this->loaded[$part->value] ?? '');
        } catch (ValidationException $invalid) {
            foreach ($invalid->errors() as $key => $messages) {
                $this->addError("data.{$type}.{$key}", (string) $messages[0]);
            }

            throw $invalid;
        }

        $this->loaded[$part->value] = $parts->token($part);
        $this->getSchema('form')?->fill([...(array) $this->getSchema('form')->getRawState(), $type => $this->storedBlocks()[$type]['data'] ?? []]);
    }

    /**
     * One entry for each field group that holds engine values, in the Structure tab's order, then any stored engine block that has no
     * field group. A field group you made yourself has no engine values here, so it is left out (see `ownGroups()`).
     *
     * @return list<array{type: string, part: ContractPartName, title: string, block: Block, stage: string}>
     */
    protected function detailEntries(): array
    {
        $registry = app(BlockRegistry::class);
        $entries = [];

        foreach ($this->board()['cards'] as $card) {
            $definition = ComponentCatalogue::find($card['component']);
            $type = $definition['block'] ?? null;

            if ($type !== null && ! isset($entries[$type])) {
                $block = $registry->forPart($definition['part'])[$type] ?? null;
                $block instanceof Block && $entries[$type] = ['type' => $type, 'part' => $definition['part'], 'title' => (string) $card['name'], 'block' => $block, 'stage' => (string) $definition['stage']];
            }
        }

        foreach ($this->storedParts() as $part => $blocks) {
            foreach ($blocks as $stored) {
                $block = ContractPartName::tryFrom($part) === null ? null : ($registry->forPart(ContractPartName::from($part))[$stored['type']] ?? null);

                if ($block instanceof Block && ! $block instanceof BlueprintBlock && ! $block instanceof CustomFieldsBlock && ! isset($entries[$stored['type']])) {
                    $entries[$stored['type']] = ['type' => $stored['type'], 'part' => ContractPartName::from($part), 'title' => $block->label(), 'block' => $block, 'stage' => self::stageOfBlock($stored['type'])];
                }
            }
        }

        return array_values($entries);
    }

    /**
     * The Details steps: one per field group, with the same name and in the same order as the Structure tab, so a field group in
     * Structure is the step of the same name here. A step holds the field group's engine card (`entries`) and the fields people added
     * to it (`added`); a field group with only added fields is a step too. A step is done when the Go live check finds nothing missing
     * in any of its field groups, each of its cards has been saved at least once, and no required added field is empty.
     *
     * @return list<array{key: string, label: string, entries: list<array{type: string, part: ContractPartName, title: string, block: Block, stage: string}>, added: list<array<string, mixed>>, done: bool, reasons: list<array{group: string|null, text: string}>}>
     */
    protected function detailSteps(): array
    {
        $missing = app(GoLiveChecklist::class)->items();
        $stored = $this->storedBlocks();
        $entries = array_column($this->detailEntries(), null, 'type');
        $groups = [];
        $stepOfCard = [];

        foreach ($this->board()['cards'] as $card) {
            $type = ComponentCatalogue::find($card['component'])['block'] ?? null;
            $entry = $type !== null ? ($entries[$type] ?? null) : null;
            $group = $this->addedFields($card);

            if ($entry === null && $group === null) {
                continue;
            }

            $type !== null && $entry !== null && $entries[$type] = null;
            $name = (string) (ComponentCatalogue::find($card['component'])['label'] ?? '');
            $at = $stepOfCard[(string) ($card['within'] ?? '')] ?? null;

            // A card inside another (Sites inside People and places) is filled in on its step: one section, one step.
            if ($at !== null) {
                $entry === null || $groups[$at]['entries'][] = $entry;
                $group === null || $groups[$at]['added'][] = $group;
                $groups[$at]['names'][] = (string) $card['name'];
                $groups[$at]['names'][] = $name;

                continue;
            }

            $stepOfCard[(string) $card['id']] = count($groups);
            $groups[] = ['key' => $entry === null ? (string) $card['id'] : $entry['type'], 'label' => (string) $card['name'], 'entries' => $entry === null ? [] : [$entry], 'added' => $group === null ? [] : [$group], 'names' => [$name]];
        }

        $steps = array_map(fn (array $step): array => $this->stepOf($step['key'], $step['label'], $step['entries'], $step['added'], $missing, $stored, $step['names']), $groups);

        foreach ($entries as $entry) {
            $entry === null || $steps[] = $this->stepOf($entry['type'], $entry['title'], [$entry], [], $missing, $stored);
        }

        return $steps;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  list<array<string, mixed>>  $added
     * @param  list<array{group: string, text: string, where: string}>  $missing  the Go live checklist, the one source of the reasons
     * @param  array<string, array<string, mixed>>  $stored
     * @param  list<string>  $names  other names the checklist may use for this step's field group (its catalogue name)
     * @return array{key: string, label: string, entries: list<array<string, mixed>>, added: list<array<string, mixed>>, done: bool, reasons: list<array{group: string|null, text: string}>}
     */
    private function stepOf(string $key, string $label, array $entries, array $added, array $missing, array $stored, array $names = []): array
    {
        $names = array_filter([$label, ...array_column($entries, 'title'), ...$names, ...array_map(fn (array $entry): string => (string) $this->catalogueLabelOf($entry['type']), $entries)]);
        $reasons = [];

        foreach ($missing as $item) {
            in_array($item['group'], $names, true) && $item['where'] !== 'people' && $reasons[] = ['group' => $item['group'], 'text' => ucfirst($item['text'])];
        }

        foreach ($entries as $entry) {
            $entry['block']->rules() !== [] && ! isset($stored[$entry['type']]) && $reasons[] = ['group' => null, 'text' => 'Not saved yet'];
        }

        foreach ($added as $group) {
            foreach ($group['editable'] as $field) {
                ($field['required'] ?? false) === true && $field['type'] !== 'yes_no' && ! isset($group['values'][$field['key']]) && $reasons[] = ['group' => null, 'text' => 'Fill in '.$field['label']];
            }
        }

        return ['key' => $key, 'label' => $label, 'entries' => $entries, 'added' => $added, 'done' => $reasons === [], 'reasons' => $reasons];
    }

    private function catalogueLabelOf(string $blockType): ?string
    {
        foreach (ComponentCatalogue::all() as $component) {
            if ($component['block'] === $blockType && $component['placeable']) {
                return (string) $component['label'];
            }
        }

        return null;
    }

    /**
     * The fields people added to a field group (not the built-in ones), sorted by where each value is entered. Null when it has none.
     *
     * @param  array<string, mixed>  $card  a card of the board
     * @return array{card: string, part: ContractPartName, blockKey: string, title: string, hasEngine: bool, editable: list<array<string, mixed>>, person: list<array<string, mixed>>, elsewhere: list<array{array<string, mixed>, string}>, lines: list<string>, link: bool, values: array<string, mixed>}|null
     */
    private function addedFields(array $card): ?array
    {
        $block = null;

        foreach ($this->storedParts()[$card['part']] ?? [] as $stored) {
            if ($stored['type'] === BlueprintBlock::TYPE && ($stored['key'] ?? null) === $card['id']) {
                $block = $stored;
            }
        }

        $fields = array_values(array_filter($block['data']['fields'] ?? [], fn (array $field): bool => ($field['engine'] ?? null) === null));

        if ($block === null || $fields === []) {
            return null;
        }

        $perPerson = ($block['data']['component'] ?? null) === FieldValues::PEOPLE_COMPONENT;
        $editable = [];
        $person = [];
        $elsewhere = [];
        $lines = [];
        $link = false;

        foreach ($fields as $field) {
            $label = (string) $field['label'];
            $home = FieldValues::home($field, $perPerson);

            if (isset(FieldValues::LATER[$field['type']])) {
                $lines[] = $label.': '.FieldValues::LATER[$field['type']];
            } elseif (($field['from'] ?? null) !== null) {
                $lines[] = $label.': Takes its choices from another field, so it is filled in a later step.';
            } elseif ($home === FieldValues::ORDER_FORM) {
                $elsewhere[] = [$field, FieldSettings::askedAtCheckout($field) ? 'Asked on the order form, so people fill it in when they order.' : 'Asked on the order form in a later step.'];
            } elseif ($home === FieldValues::PERSON) {
                $person[] = $field;
            } else {
                $editable[] = $field;
            }
        }

        return [
            'card' => (string) $card['id'], 'part' => ContractPartName::from((string) $card['part']), 'blockKey' => (string) $block['key'], 'title' => (string) $card['name'],
            'hasEngine' => (ComponentCatalogue::find($card['component'])['block'] ?? null) !== null, 'editable' => $editable, 'person' => $person, 'elsewhere' => $elsewhere, 'lines' => $lines, 'link' => $link,
            'values' => (array) ($block['data']['values'] ?? []),
        ];
    }

    /**
     * The card of added fields on a step: its own inputs, then a plain line for each field whose value is entered elsewhere.
     *
     * @param  array<string, mixed>  $group
     */
    private function addedFieldsSection(array $group, bool $canEdit): Section
    {
        $people = $group['link'] && PeopleDirectory::canAccess() ? PeopleDirectory::getUrl(['contract' => $this->contract()->slug]) : null;

        return Section::make($group['hasEngine'] ? 'Fields you added' : $group['title'])
            ->id('details-fields-'.$group['card'])
            ->statePath('values.'.$group['card'])
            ->schema([
                ...array_map(fn (array $field): Component => FieldValueInputs::make($field, $canEdit), $group['editable']),
                ...$this->peopleRows($group, $canEdit),
                ...array_map(fn (array $shown): Component => FieldValueInputs::make($shown[0], false)->statePath('none.'.$shown[0]['key'])->dehydrated(false)->helperText($shown[1]), $group['elsewhere']),
                ...array_map(fn (string $line): Text => Text::make($line)->color('gray'), $group['lines']),
                ...($people === null ? [] : [Actions::make([Action::make('openPeople'.$group['card'])->label('Open People')->icon('heroicon-m-arrow-top-right-on-square')->color('gray')->url($people)])]),
            ]);
    }

    /**
     * Per-person fields, entered right here: one row for each person of the contract, one input for each field. With no people yet,
     * a line says where people are added.
     *
     * @param  array<string, mixed>  $group
     * @return list<Component>
     */
    private function peopleRows(array $group, bool $canEdit): array
    {
        if ($group['person'] === []) {
            return [];
        }

        $people = $this->contractPeople();

        if ($people->isEmpty()) {
            return [
                ...array_map(fn (array $field): Component => FieldValueInputs::make($field, false)->statePath('none.'.$field['key'])->dehydrated(false)
                    ->helperText('Filled in for each person. This contract has no people yet: add them on People and sites, and a box appears here for each of them.'), $group['person']),
                Actions::make([Action::make('addPeople'.$group['card'])->label('Go to People and sites')->color('gray')->url(static::getUrl(['contract' => $this->contract()->slug, 'tab' => 'people']))]),
            ];
        }

        $columns = ['default' => 1, 'md' => count($group['person']) + 1];
        $rows = [Grid::make($columns)->schema([
            Text::make('Person')->weight('semibold'),
            ...array_map(fn (array $field): Text => Text::make((string) $field['label'])->weight('semibold'), $group['person']),
        ])];

        foreach ($people as $membership) {
            $rows[] = Grid::make($columns)
                ->statePath('people.'.$membership->getKey())
                ->schema([
                    Text::make((string) ($membership->user->name ?? $membership->user->email ?? 'Person')),
                    ...array_map(fn (array $field): Component => FieldValueInputs::make($field, $canEdit)->hiddenLabel(), $group['person']),
                ]);
        }

        if ($people->count() === self::PEOPLE_ROWS) {
            $rows[] = Text::make('The first '.self::PEOPLE_ROWS.' people are shown. For more, open each person on People or import a file.')->color('gray');
        }

        return $rows;
    }

    /** @return Collection<int, Membership> the contract's people, by name, at most PEOPLE_ROWS */
    private function contractPeople(): Collection
    {
        return Membership::query()->with('user')->orderBy('id')->limit(self::PEOPLE_ROWS)->get();
    }

    /**
     * Saves the per-person values typed on this step, one person at a time, through the same checks as the People record.
     *
     * @param  array<string, mixed>  $group
     */
    private function storePeople(array $group): void
    {
        $raw = (array) ($this->getSchema('form')?->getRawState()['values'][$group['card']]['people'] ?? []);
        $service = app(PersonFieldValues::class);

        foreach ($this->contractPeople() as $membership) {
            $given = (array) ($raw[$membership->getKey()] ?? []);
            $values = [];

            foreach ($group['person'] as $field) {
                $values[$field['key']] = FieldValueInputs::value($field, $given[$field['key']] ?? null);
            }

            try {
                $service->save($membership, $values, $this->staff());
            } catch (ValidationException $invalid) {
                foreach ($invalid->errors() as $key => $messages) {
                    $this->addError("data.values.{$group['card']}.people.{$membership->getKey()}.{$key}", (string) $messages[0]);
                }

                throw $invalid;
            }
        }
    }

    /**
     * What the added fields' inputs hold: the stored values, money in dollars.
     *
     * @param  array<string, mixed>  $group
     * @return array<string, mixed>
     */
    private function valueState(array $group): array
    {
        $state = [];

        foreach ($group['editable'] as $field) {
            $state[$field['key']] = FieldValueInputs::state($field, $group['values'][$field['key']] ?? null);
        }

        foreach (($group['person'] ?? []) === [] ? [] : $this->contractPeople() as $membership) {
            foreach ($group['person'] as $field) {
                $state['people'][$membership->getKey()][$field['key']] = FieldValueInputs::state($field, ((array) $membership->field_values)[$field['key']] ?? null);
            }
        }

        return $state;
    }

    /**
     * Stores the values typed into one field group's added fields, through ContractParts::saveValues(), which checks each against its type.
     * A refusal lands on the field's own input.
     *
     * @param  array<string, mixed>  $group
     */
    private function storeValues(array $group): void
    {
        $raw = (array) ($this->getSchema('form')?->getRawState()['values'][$group['card']] ?? []);
        $values = [];

        foreach ($group['editable'] as $field) {
            $values[$field['key']] = FieldValueInputs::value($field, $raw[$field['key']] ?? null);
        }

        $parts = app(ContractParts::class);
        $part = $group['part'];

        try {
            $parts->saveValues($part, $group['blockKey'], $values, $this->staff(), $this->loaded[$part->value] ?? '');
        } catch (ValidationException $invalid) {
            foreach ($invalid->errors() as $key => $messages) {
                $this->addError("data.values.{$group['card']}.{$key}", (string) $messages[0]);
            }

            throw $invalid;
        }

        $this->loaded[$part->value] = $parts->token($part);
        $state = (array) $this->getSchema('form')?->getRawState();
        $state['values'][$group['card']] = $this->valueState([...$group, 'values' => $values]);
        $this->getSchema('form')?->fill($state);
    }

    /**
     * The open step: the one in the address (`?step=`), or the first. Filament builds the form before mount, so the address is read
     * here too.
     *
     * @return array{key: string, label: string, entries: list<array{type: string, part: ContractPartName, title: string, block: Block, stage: string}>, added: list<array<string, mixed>>, done: bool, reasons: list<array{group: string|null, text: string}>}|null
     */
    protected function currentDetailStep(): ?array
    {
        $steps = $this->detailSteps();
        $wanted = $this->step !== '' ? $this->step : (string) request()->query('step', '');

        return collect($steps)->firstWhere('key', $wanted) ?? ($steps[0] ?? null);
    }

    /** Main admin does not ask about ordering for other people: it follows "Who signs in and orders?" in People and places. The line says what it is now. */
    private function orderingForOthersLine(): Text
    {
        $who = $this->storedBlocks()[StructureLimitsBlock::TYPE]['data'][StructureLimitsBlock::WHO_ORDERS] ?? $this->storedBlocks()['who_can_order']['data']['who_orders'] ?? null;
        $answer = is_string($who) ? (StructureLimitsBlock::WHO_SIGNS_IN[$who] ?? null) : null;
        $allowed = AccessCeilingBlock::withOrderingFrom([], $answer === null ? null : $who) === [ClientPermissions::ORDER_FOR_OTHERS];

        return Text::make($answer === null
            ? 'Order for other people: follows “Who signs in and orders?” in People and places, which is not answered yet.'
            : 'Order for other people: '.($allowed ? 'allowed' : 'not allowed').', from People and places (“'.$answer.'”).')
            ->color('gray');
    }

    /** When orders open: the first version's start; on a draft it is chosen in the Go live dialog. A status line, so it stays visible. */
    private function startLine(): Text
    {
        $first = ContractVersion::query()->where('contract_id', $this->contractId)->orderBy('effective_from')->value('effective_from');
        $text = $first === null
            ? 'Orders open: Chosen when you press Go live'
            : 'Orders open on '.CarbonImmutable::parse($first)->timezone('Australia/Sydney')->format('d/m/Y');

        return Text::make($text);
    }

    /** The stage of an engine block that is stored but not on the board: the stage of the ready-made field group built on it. */
    private static function stageOfBlock(string $type): string
    {
        foreach (ComponentCatalogue::all() as $definition) {
            if (($definition['block'] ?? null) === $type) {
                return (string) $definition['stage'];
            }
        }

        return ComponentCatalogue::SHARED;
    }

    /** How many field groups of this contract have no step here: the ones people made themselves that have no field yet. */
    protected function ownGroups(): int
    {
        $keys = array_column($this->detailSteps(), 'key');

        return count(array_filter($this->board()['cards'], fn (array $card): bool => (ComponentCatalogue::find($card['component'])['block'] ?? null) === null && ! in_array((string) $card['id'], $keys, true)));
    }

    /** @return array<string, array{type: string, key: string|null, data: array<string, mixed>}> stored engine blocks by type */
    private function storedBlocks(): array
    {
        $out = [];

        foreach (ContractPart::query()->get() as $part) {
            foreach ($part->blocks as $block) {
                $out[$block['type']] = $block;
            }
        }

        return $out;
    }

    private function catalogueLink(): Actions
    {
        $url = ContractCatalogue::canAccess() ? ContractCatalogue::getUrl(['contract' => $this->contract()->slug]) : null;

        return Actions::make([Action::make('openCatalogue')->label('Open the catalogue')->icon('heroicon-m-arrow-top-right-on-square')->color('gray')->url($url)])->visible($url !== null);
    }

    /**
     * The form gives each repeater row an id as its key; stored rows are plain lists.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function relist(array $data): array
    {
        return array_map(fn (mixed $value): mixed => is_array($value) && ! array_is_list($value) && array_filter($value, 'is_array') === $value ? array_values($value) : $value, $data);
    }
}
