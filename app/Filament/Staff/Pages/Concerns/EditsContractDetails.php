<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions;
use App\ContractEngine\AccountAddresses as AccountAddressesEngine;
use App\ContractEngine\AccountTree;
use App\ContractEngine\Blocks\AccessCeilingBlock;
use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Blocks\ContractDatesBlock;
use App\ContractEngine\Blocks\CustomFieldsBlock;
use App\ContractEngine\Blocks\InvoiceScheduleBlock;
use App\ContractEngine\Blocks\ProductsBlock;
use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\ContractEngine\Components\BranchFieldValues;
use App\ContractEngine\Components\BuiltInFields;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\FieldSettings;
use App\ContractEngine\Components\FieldUse;
use App\ContractEngine\Components\FieldValues;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\ContractParts;
use App\ContractEngine\StructureLimits;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Enums\FieldFilledBy;
use App\Filament\Outcome;
use App\Filament\Staff\BuiltInFieldInputs;
use App\Filament\Staff\FieldValueInputs;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Staff\Cents;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ContractPriceGridInput;
use App\Models\Account;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\UserInvitation;
use App\People\PersonFieldValues;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;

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

    /** The key of the Products and prices step. */
    private const PRODUCTS_STEP = 'products';

    /** How many of the contract's variants the Products and prices step lists with a price box. */
    private const PRICE_ROWS = 200;

    /** The steps that can hold a value for each branch or site (plan piece 6): the "Same for all / Per branch or site" switch. */
    private const PER_BRANCH_STEPS = ['products', 'who_pays', 'approval', 'delivery', 'invoice_schedule', 'returns'];

    /** @var array<string, mixed>|null the form state: one entry for each block type, its values */
    public ?array $data = [];

    /** "Same for all" (`all`) or "Per branch or site" (`branch`). Only a step that can hold per-branch values honours `branch` (see scopeIsBranch). */
    #[Url(as: 'scope')]
    public string $scope = 'all';

    /** The branch or site whose values the "Per branch or site" view shows (0 is the first). Always read again inside the contract. */
    #[Url(as: 'branch')]
    public int $branch = 0;

    public function form(Schema $schema): Schema
    {
        $canEdit = self::permits(ContractParts::UPDATE_PERMISSION);
        $open = $this->tab === ContractBlueprint::DETAILS && $this->contractId !== 0;
        $open && $this->enterContract(); // Filament builds the form before mount and hydrate have run

        $step = $open ? $this->currentDetailStep() : null;

        if ($step === null) {
            return $schema->statePath('data')->components([]);
        }

        $builtIn = BuiltInFields::forContract();
        $body = [];

        if ($this->scopeIsBranch($step)) {
            // Per branch or site: only the fields people added can hold a value for each branch (the engine's own settings are for all).
            $body[] = View::make('filament.staff.contract-builder.details-branches')->viewData(fn (): array => ['branches' => $this->scopeView()['branches']]);

            foreach ($step['added'] as $group) {
                $group['editable'] === [] || $body[] = $this->addedFieldsSection($group, $canEdit, branch: true);
            }
        } else {
            $body = $this->stepOpening($step);

            foreach ($step['entries'] as $entry) {
                $block = $entry['block'];
                $type = $entry['type'];

                // Products and prices is drawn by its own section (stepOpening): the products are picked and priced right in the step.
                if ($block instanceof ProductsBlock) {
                    continue;
                }

                $fields = $block->fields();
                BuiltInFieldInputs::apply($fields, ComponentCatalogue::forBlockType($type), $builtIn);
                BuiltInFieldInputs::chipsWithAdd($fields);
                $details = [
                    ...($block instanceof ContractDatesBlock ? [$this->startField()] : []),
                    ...$fields,
                    ...($block instanceof AccessCeilingBlock ? [$this->orderingForOthersField()] : []),
                ];

                // A step with more than one engine card names each; a step with one has its name in the card's header.
                $body[] = Group::make([
                    ...(count($step['entries']) > 1 && $entry['title'] !== $step['label'] ? [View::make('filament.staff.contract-builder.details-subheading')->viewData(['title' => $entry['title'], 'tip' => $block->description()])] : []),
                    ...$details,
                ])->statePath($type)->id('details-'.$type);
            }

            foreach ($step['added'] as $group) {
                $body[] = $this->addedFieldsSection($group, $canEdit);
            }

            $body = [...$body, ...$this->stepClosing($step)];
        }

        $body[] = View::make('filament.staff.contract-builder.details-add-field')->viewData(fn (): array => $this->addFieldView());

        $heading = new HtmlString(view('filament.staff.contract-builder.details-title', ['title' => $step['label'], 'tip' => $this->stepTip($step)])->render());

        return $schema->statePath('data')->components([
            Section::make($heading)->id('details-step')
                ->afterHeader([View::make('filament.staff.contract-builder.details-scope')->viewData(fn (): array => $this->scopeView())])
                ->schema($body)
                ->disabled(! $canEdit),
        ]);
    }

    /**
     * The words of the step's (i) "About this step": what each of its engine cards says about itself, then any notes about this contract.
     *
     * @param  array<string, mixed>  $step
     */
    private function stepTip(array $step): string
    {
        $parts = [];

        foreach ($step['entries'] as $entry) {
            $parts[] = $entry['block']->description();
        }

        $parts === [] && $parts[] = $step['key'] === self::PRODUCTS_STEP
            ? 'The products this contract sells and their contract prices. Pick products from the catalogue, then set the price of each variant. A blank price box leaves the price as it is.'
            : 'The fields you added to '.$step['label'].'.';

        $this->contract()->status === ContractStatus::Live && $parts[] = 'This contract is live. Changes you save here are drafts and reach clients when you publish.';
        self::permits(ContractParts::UPDATE_PERMISSION) || $parts[] = 'You can look at these values but not change them.';

        return implode(' ', array_filter($parts));
    }

    /**
     * What a step shows before its cards, so it can be finished inside the step: Main admin (choose or invite the main admin) and
     * Products and prices (pick the contract's products and set their prices).
     *
     * @param  array<string, mixed>  $step
     * @return list<Component>
     */
    private function stepOpening(array $step): array
    {
        return match ($step['key']) {
            'access_ceiling' => [Group::make([
                View::make('filament.staff.contract-builder.details-subheading')->viewData(['title' => 'Choose the main admin', 'tip' => 'Runs the contract for the client. They invite their own people, within what you tick below. Choose someone already in this contract or invite them by email, and place them in an account (the head office by default).']),
                View::make('filament.staff.contract-builder.step-main-admin')->viewData(fn (): array => $this->mainAdminView()),
            ])->id('details-main-admin')],
            'products' => $this->productsSections(),
            'allowance' => $this->allowanceSections(),
            default => [],
        };
    }

    /**
     * What a step shows after its cards: People and places lists the contract's sites with add, edit and remove.
     *
     * @param  array<string, mixed>  $step
     * @return list<Component>
     */
    private function stepClosing(array $step): array
    {
        return match ($step['key']) {
            'structure_limits' => [Group::make([
                View::make('filament.staff.contract-builder.details-subheading')->viewData(['title' => 'Sites and delivery addresses', 'tip' => 'The head office and the places under it. Each site has a delivery address. A site that still has people, branches or an allowance rule can’t be removed until they are moved.']),
                View::make('filament.staff.contract-builder.step-sites')->viewData(fn (): array => $this->sitesView()),
            ])->id('details-sites')],
            default => [],
        };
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

        $state['prices'] = $this->priceState();
        $state['branchValues'] = $this->branchState();
        $state[self::ALLOWANCE_STATE] = $this->allowanceState();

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
        $branch = $this->scopeIsBranch($step);
        $saved = Outcome::run(function () use ($editable, $step, $branch): void {
            if ($branch) {
                foreach ($step['added'] as $group) {
                    $group['editable'] === [] || $this->storeBranchValues($group);
                }

                return;
            }

            foreach ($editable as $entry) {
                $this->storeCard($entry);
            }

            foreach ($step['added'] as $group) {
                $group['editable'] === [] || $this->storeValues($group);
                $group['person'] === [] || $this->storePeople($group);
            }

            if ($step['key'] === self::PRODUCTS_STEP) {
                $this->ensureProductsBlock();
                self::permits('Update:ContractPrice') && $this->storePrices();
            }

            $step['key'] === self::ALLOWANCE_STEP && $this->storeAllowance();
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
     * @return list<array{key: string, label: string, card: string|null, entries: list<array{type: string, part: ContractPartName, title: string, block: Block, stage: string}>, added: list<array<string, mixed>>, done: bool, reasons: list<array{group: string|null, text: string}>}>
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
            $groups[] = ['key' => $entry === null ? (string) $card['id'] : $entry['type'], 'label' => (string) $card['name'], 'entries' => $entry === null ? [] : [$entry], 'added' => $group === null ? [] : [$group], 'names' => [$name], 'card' => (string) $card['id']];
        }

        $steps = array_map(fn (array $step): array => $this->stepOf($step['key'], $step['label'], $step['entries'], $step['added'], $missing, $stored, $step['names'], $step['card']), $groups);

        foreach ($entries as $entry) {
            $entry === null || $steps[] = $this->stepOf($entry['type'], $entry['title'], [$entry], [], $missing, $stored);
        }

        // Products and prices is always a step: the products are picked and priced in it, whether or not the contract stores the old
        // product selection block.
        if (! in_array(self::PRODUCTS_STEP, array_column($steps, 'key'), true)) {
            $products = $this->stepOf(self::PRODUCTS_STEP, 'Products and prices', [], [], $missing, $stored);
            $before = array_search('decoration', array_column($steps, 'key'), true); // Embroidery is set up on the products picked here
            array_splice($steps, $before === false ? count($steps) : $before, 0, [$products]);
        }

        // Allowance is always a step: items, money or none are chosen in it, whether or not the contract stores the allowance card.
        if (! in_array(self::ALLOWANCE_STEP, array_column($steps, 'key'), true)) {
            $block = app(BlockRegistry::class)->forPart(ContractPartName::Ordering)[self::ALLOWANCE_STEP] ?? null;
            $entry = $block instanceof Block ? ['type' => self::ALLOWANCE_STEP, 'part' => ContractPartName::Ordering, 'title' => 'Allowance', 'block' => $block, 'stage' => self::stageOfBlock(self::ALLOWANCE_STEP)] : null;
            $after = array_search('approval', array_column($steps, 'key'), true);
            array_splice($steps, $after === false ? count($steps) : $after + 1, 0, [$this->stepOf(self::ALLOWANCE_STEP, 'Allowance', $entry === null ? [] : [$entry], [], $missing, $stored)]);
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
    private function stepOf(string $key, string $label, array $entries, array $added, array $missing, array $stored, array $names = [], ?string $card = null): array
    {
        // The product selection is the "Products" group of the Go live check, shown under Products and prices.
        if ($key === self::PRODUCTS_STEP) {
            $label = 'Products and prices';
        }

        $key === self::ALLOWANCE_STEP && $label = 'Allowance';

        $names = array_filter([$label, ...array_column($entries, 'title'), ...$names, ...array_map(fn (array $entry): string => (string) $this->catalogueLabelOf($entry['type']), $entries), ...($key === self::PRODUCTS_STEP ? ['Products'] : [])]);
        $reasons = [];

        foreach ($missing as $item) {
            in_array($item['group'], $names, true) && $reasons[] = ['group' => $item['group'], 'text' => ucfirst($item['text'])];
        }

        foreach ($entries as $entry) {
            $entry['block']->rules() !== [] && $key !== self::ALLOWANCE_STEP && ! isset($stored[$entry['type']]) && $reasons[] = ['group' => null, 'text' => 'Not saved yet'];
        }

        if ($key === self::PRODUCTS_STEP && ($unpriced = $this->unpricedProducts()) > 0) {
            $reasons[] = ['group' => null, 'text' => 'Set a price for '.$unpriced.($unpriced === 1 ? ' product' : ' products')];
        }

        foreach ($added as $group) {
            foreach ($group['editable'] as $field) {
                ($field['required'] ?? false) === true && $field['type'] !== 'yes_no' && ! isset($group['values'][$field['key']]) && $reasons[] = ['group' => null, 'text' => 'Fill in '.$field['label']];
            }
        }

        return ['key' => $key, 'label' => $label, 'entries' => $entries, 'added' => $added, 'done' => $reasons === [], 'reasons' => $reasons, 'card' => $card];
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
     * The fields people added to a step: its own inputs, then a read-only box for each field whose value is entered elsewhere. In the
     * "Per branch or site" view the inputs hold the chosen branch's values instead of the contract's.
     *
     * @param  array<string, mixed>  $group
     */
    private function addedFieldsSection(array $group, bool $canEdit, bool $branch = false): Group
    {
        $readonly = fn (string $label, string $value, string $tip): Component => View::make('filament.staff.contract-builder.details-readonly')->viewData(['label' => $label, 'value' => $value, 'tip' => $tip]);

        return Group::make([
            ...($group['hasEngine'] && ! $branch ? [View::make('filament.staff.contract-builder.details-subheading')->viewData(['title' => 'Fields you added', 'tip' => 'The fields you added to this step. Their values are filled in here, or where each one says.'])] : []),
            ...array_map(fn (array $field): Component => FieldValueInputs::make($field, $canEdit)->hintIcon('heroicon-o-information-circle', tooltip: FieldUse::line($field)), $group['editable']),
            ...($branch ? [] : $this->peopleRows($group, $canEdit)),
            ...($branch ? [] : array_map(fn (array $shown): Component => $readonly((string) $shown[0]['label'], 'Asked on the order form', $shown[1]), $group['elsewhere'])),
            ...($branch ? [] : array_map(fn (string $line): Component => $readonly(strstr($line, ':', true) ?: $line, 'Coming later', $line), $group['lines'])),
        ])->statePath(($branch ? 'branchValues.' : 'values.').$group['card'])->id('details-fields-'.$group['card'].($branch ? '-branch' : ''));
    }

    /**
     * Per-person fields, entered right here: a box of people, one row for each person of the contract, one input for each field. With no
     * people yet, a read-only box says where people are added.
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
            return array_map(fn (array $field): Component => View::make('filament.staff.contract-builder.details-readonly')->viewData([
                'label' => (string) $field['label'], 'value' => 'Filled in for each person',
                'tip' => 'Filled in for each person. This contract has no people yet: add them on People and sites, and a box appears here for each of them.',
            ]), $group['person']);
        }

        $several = count($group['person']) > 1;
        $columns = ['default' => 1, 'md' => count($group['person']) + 1];
        $rows = [];

        if ($several) {
            $rows[] = Grid::make($columns)->extraAttributes(['class' => 'cbd-prow cbd-phead'])->schema([
                Text::make('Person')->weight('semibold'),
                ...array_map(fn (array $field): Text => Text::make((string) $field['label'])->weight('semibold'), $group['person']),
            ]);
        }

        foreach ($people as $membership) {
            $rows[] = Grid::make($columns)->extraAttributes(['class' => 'cbd-prow'])
                ->statePath('people.'.$membership->getKey())
                ->schema([
                    Text::make((string) ($membership->user->name ?? $membership->user->email ?? 'Person')),
                    ...array_map(fn (array $field): Component => FieldValueInputs::make($field, $canEdit)->hiddenLabel(), $group['person']),
                ]);
        }

        if ($people->count() === self::PEOPLE_ROWS) {
            $rows[] = Text::make('The first '.self::PEOPLE_ROWS.' people are shown. For more, open each person on People or import a file.')->color('gray');
        }

        return [
            ...($several ? [] : [View::make('filament.staff.contract-builder.details-label')->viewData(['label' => (string) $group['person'][0]['label'], 'tip' => FieldUse::line($group['person'][0]), 'required' => ($group['person'][0]['required'] ?? false) === true])]),
            Group::make($rows)->extraAttributes(['class' => 'cbd-people']),
        ];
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
     * @return array{key: string, label: string, card: string|null, entries: list<array{type: string, part: ContractPartName, title: string, block: Block, stage: string}>, added: list<array<string, mixed>>, done: bool, reasons: list<array{group: string|null, text: string}>}|null
     */
    protected function currentDetailStep(): ?array
    {
        $steps = $this->detailSteps();
        $wanted = $this->step !== '' ? $this->step : (string) request()->query('step', '');

        return collect($steps)->firstWhere('key', $wanted) ?? ($steps[0] ?? null);
    }

    /** Main admin does not ask about ordering for other people: it follows "Who signs in and orders?" in People and places. The box says what it is now. */
    private function orderingForOthersField(): Component
    {
        $who = $this->storedBlocks()[StructureLimitsBlock::TYPE]['data'][StructureLimitsBlock::WHO_ORDERS] ?? $this->storedBlocks()['who_can_order']['data']['who_orders'] ?? null;
        $answer = is_string($who) ? (StructureLimitsBlock::WHO_SIGNS_IN[$who] ?? null) : null;
        $allowed = AccessCeilingBlock::withOrderingFrom([], $answer === null ? null : $who) === [ClientPermissions::ORDER_FOR_OTHERS];

        return View::make('filament.staff.contract-builder.details-readonly')->viewData([
            'label' => 'Order for other people',
            'value' => $answer === null ? 'Not decided yet' : ($allowed ? 'Allowed' : 'Not allowed'),
            'tip' => $answer === null
                ? 'Order for other people: follows “Who signs in and orders?” in People and places, which is not answered yet.'
                : 'Order for other people: '.($allowed ? 'allowed' : 'not allowed').', from People and places (“'.$answer.'”).',
        ]);
    }

    /** When orders open: the first version's start; on a draft it is chosen on the Go live screen. A read-only box, so it stays visible. */
    private function startField(): Component
    {
        $first = ContractVersion::query()->where('contract_id', $this->contractId)->orderBy('effective_from')->value('effective_from');

        return View::make('filament.staff.contract-builder.details-readonly')->viewData([
            'label' => 'Orders open on',
            'value' => $first === null ? 'Chosen when you press Go live' : CarbonImmutable::parse($first)->timezone('Australia/Sydney')->format('d/m/Y'),
            'tip' => 'When clients can start ordering. A draft gets its date when you press Go live.',
        ]);
    }

    // ---- Same for all / Per branch or site ----

    /** Can this step hold a value for each branch or site? Only the steps of plan piece 6, and only for the fields people added to them. */
    /** @param array<string, mixed> $step */
    private function stepHoldsBranchValues(array $step): bool
    {
        return in_array($step['key'], self::PER_BRANCH_STEPS, true) && collect($step['added'])->contains(fn (array $group): bool => $group['editable'] !== []);
    }

    /** Is the step showing the "Per branch or site" view? Never trusted from the address: a step that cannot hold per-branch values ignores it. */
    /** @param array<string, mixed> $step */
    private function scopeIsBranch(array $step): bool
    {
        return $this->scope === 'branch' && $this->stepHoldsBranchValues($step);
    }

    /**
     * What the switch in the step's header draws: the two choices, whether "Per branch or site" is offered, and the branches and sites to pick.
     *
     * @return array{show: bool, branchOn: bool, branchable: bool, branches: list<array{id: int, name: string, on: bool}>}
     */
    private function scopeView(): array
    {
        $step = $this->currentDetailStep();
        $show = $step !== null && in_array($step['key'], self::PER_BRANCH_STEPS, true);
        $branchOn = $step !== null && $this->scopeIsBranch($step);
        $branches = [];

        if ($branchOn) {
            $chosen = $this->branchId();

            foreach (Account::query()->orderBy('id')->get() as $account) {
                $branches[] = ['id' => (int) $account->getKey(), 'name' => (string) $account->name, 'on' => $account->getKey() === $chosen];
            }
        }

        return ['show' => $show, 'branchOn' => $branchOn, 'branchable' => $step !== null && $this->stepHoldsBranchValues($step), 'branches' => $branches];
    }

    public function setScope(string $scope): void
    {
        $this->enterContract();
        $step = $this->currentDetailStep();
        abort_if($step === null, 404);
        $this->scope = $scope === 'branch' && $this->stepHoldsBranchValues($step) ? 'branch' : 'all';
        $this->fillDetails();
    }

    /** Opens another branch's values. The branch is read inside this contract, so another contract's branch is a 404. */
    public function setBranch(int $id): void
    {
        $this->enterContract();
        $this->branch = (int) Account::query()->findOrFail($id)->getKey();
        $this->fillDetails();
    }

    /** The branch whose values show: the chosen one when it is in this contract, otherwise the first. */
    private function branchId(): int
    {
        $chosen = $this->branch === 0 ? null : Account::query()->find($this->branch);

        return (int) ($chosen ?? Account::query()->orderBy('id')->first())?->getKey();
    }

    /**
     * What the "Per branch or site" inputs hold: the chosen branch's stored values for each field group's added fields.
     *
     * @return array<string, array<string, mixed>>
     */
    private function branchState(): array
    {
        $account = $this->scope === 'branch' ? Account::query()->find($this->branchId()) : null;
        $state = [];

        foreach ($account === null ? [] : $this->detailSteps() as $step) {
            foreach ($step['added'] as $group) {
                foreach ($group['editable'] as $field) {
                    $state[$group['card']][$field['key']] = FieldValueInputs::state($field, ((array) $account->field_values)[$field['key']] ?? null);
                }
            }
        }

        return $state;
    }

    /**
     * Saves the typed branch values of one field group for the chosen branch, through BranchFieldValues (permission, contract and
     * checks again on the server). A refusal lands on the field's own input.
     *
     * @param  array<string, mixed>  $group
     */
    private function storeBranchValues(array $group): void
    {
        $raw = (array) ($this->getSchema('form')?->getRawState()['branchValues'][$group['card']] ?? []);
        $values = [];

        foreach ($group['editable'] as $field) {
            $values[$field['key']] = FieldValueInputs::value($field, $raw[$field['key']] ?? null);
        }

        try {
            app(BranchFieldValues::class)->save($this->branchId(), $group['card'], $values, $this->staff());
        } catch (ValidationException $invalid) {
            foreach ($invalid->errors() as $key => $messages) {
                $this->addError("data.branchValues.{$group['card']}.{$key}", (string) $messages[0]);
            }

            throw $invalid;
        }

        $this->fillDetails();
    }

    // ---- "+ Add a field" ----

    /**
     * What the "Add a field" window needs: the step's field group, the pick lists of the contract's other field groups, and the words.
     *
     * @return array<string, mixed>
     */
    private function addFieldView(): array
    {
        $step = $this->currentDetailStep();
        $card = $step['card'] ?? null;
        $sources = [];

        foreach ($card === null ? [] : $this->board()['cards'] as $other) {
            foreach ($other['fields'] as $field) {
                $field['pickable'] && $other['id'] !== $card && $sources[] = ['card' => (string) $other['id'], 'field' => (string) $field['id'], 'label' => (string) (($field['list'] && ($other['listWord'] ?? null) !== null) ? $other['listWord'] : $field['label'])];
            }
        }

        return [
            'card' => $card,
            'step' => (string) ($step['label'] ?? ''),
            'can' => $card !== null && self::permits(ContractParts::UPDATE_PERMISSION) && $this->contract()->status !== ContractStatus::Archived,
            'sources' => $sources,
            'uses' => FieldUse::LINES,
            'names' => FieldUse::NAMES,
            'showsOn' => FieldUse::SHOWS_ON,
            'later' => FieldUse::LATER,
            'provides' => FieldFilledBy::options(),
            'providesTips' => FieldFilledBy::tips(),
            'typePills' => FieldUse::TYPE_PILLS,
        ];
    }

    /**
     * "Add field" in the window: adds a field to the step's field group through the same engine path as Structure (CanvasEdits, saved by
     * saveMany under the contract lock, with the permission, the stale tokens, the rules and the audit rows). The browser sends only a card
     * id, a type, a name and plain choices; CanvasEdits refuses a card that is not this contract's.
     *
     * @param  array<string, mixed>  $input  type, label, mode, choices, source, settings, filled_by, shows_on
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function addStepField(string $card, array $input): array
    {
        $step = $this->currentDetailStep();
        abort_if($step === null || ($step['card'] ?? null) !== $card, 404);

        return $this->saveField($card, null, $input);
    }

    /** How many products the contract sells that have no contract price yet (a product counts once, whichever variant lacks the price). */
    protected function unpricedProducts(): int
    {
        if (! self::permits('ViewAny:ContractCatalogue') || $this->contractId === 0) {
            return 0;
        }

        $overview = app(ContractCatalogueWrites::class)->overview($this->openContract());
        $unpriced = [];

        foreach ($overview['variants'] as $variantId => $productId) {
            isset($overview['prices'][$variantId]) || $unpriced[$productId] = true;
        }

        return count($unpriced);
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

    /**
     * The Main admin step's chooser: who the main admin is now (name and email only for a person who may see people) and the two ways to
     * set one. Every button asks the engine again, which checks the permission, the contract and the one-main-admin rule.
     *
     * @return array<string, mixed>
     */
    private function mainAdminView(): array
    {
        $admin = Membership::query()->with(['user', 'account'])->where('is_main_admin', true)->whereNull('deactivated_at')->first();
        $seePeople = ContractBlueprint::canSeePeople();
        $held = $admin !== null && UserInvitation::query()->held()->where('membership_id', $admin->getKey())->exists();

        return [
            'chosen' => $admin !== null,
            'name' => $admin !== null && $seePeople ? (string) $admin->user?->name : null,
            'email' => $admin !== null && $seePeople ? (string) $admin->user?->email : null,
            'account' => $admin !== null && $seePeople ? (string) $admin->account?->name : null,
            'held' => $held,
            'membership' => $admin?->getKey(),
            'canInvite' => self::permits(ClientInvitations::STAFF_PERMISSION) && $this->contract()->status !== ContractStatus::Archived,
            'canChoose' => self::permits(ClientInvitations::STAFF_PERMISSION) && $seePeople && $this->contract()->status !== ContractStatus::Archived,
            'usersFull' => app(StructureLimits::class)->usage()['users_full'],
        ];
    }

    /**
     * The Sites list of the People and places step: the contract's accounts as a tree with each delivery address. Add, rename and
     * remove are the accounts actions the People and sites tab uses, and the address is saved through AccountAddresses.
     *
     * @return array<string, mixed>
     */
    private function sitesView(): array
    {
        $accounts = Account::query()->orderBy('name')->get();
        $byParent = $accounts->groupBy(fn (Account $account): int => (int) $account->parent_id);
        $people = Membership::query()->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')->pluck('account_id')->countBy();
        $rows = [];
        $walk = function (int $parent, int $depth) use (&$walk, $byParent, $people, &$rows): void {
            foreach ($byParent->get($parent, collect()) as $account) {
                $rows[] = [
                    'id' => $account->getKey(), 'name' => (string) $account->name, 'depth' => $depth, 'head' => $account->parent_id === null, 'subAgent' => (bool) $account->is_sub_agent,
                    'address' => $account->hasAddress() ? collect([$account->address_recipient, $account->address_line_one, $account->address_line_two, $account->address_suburb, $account->address_state?->value, $account->address_postcode])->filter()->implode(', ') : null,
                    'people' => (int) ($people[$account->getKey()] ?? 0),
                ];
                $walk($account->getKey(), $depth + 1);
            }
        };
        $walk(0, 0);
        $open = $this->contract()->status !== ContractStatus::Archived;

        return [
            'rows' => $rows,
            'canAdd' => $open && self::permits(AccountTree::CREATE_PERMISSION),
            'canEdit' => $open && self::permits(AccountTree::UPDATE_PERMISSION),
            'canAddress' => $open && self::permits(AccountAddressesEngine::PERMISSION),
            'branchesFull' => app(StructureLimits::class)->usage()['branches_full'],
        ];
    }

    /**
     * The Products and prices step: the products the contract sells with a price box for each variant (dollars on screen, integer cents
     * in the store), and the button that picks more from the catalogue. Prices are read again from the database when saved.
     *
     * @return list<Component>
     */
    private function productsSections(): array
    {
        $see = self::permits('ViewAny:ContractCatalogue');
        $open = $this->contract()->status !== ContractStatus::Archived;
        $canPrice = $see && self::permits('Update:ContractPrice') && $open;
        $canRemove = $see && self::permits('Update:ContractProduct') && $open;

        // Drawn when the page is, so a product just added or removed shows at once (the form is built before the action runs).
        $inputs = fn (): array => array_map(fn (array $row): TextInput => TextInput::make((string) $row['id'])
            ->label($row['product'].' · '.$row['variant'])
            ->prefix('$')->inputMode('decimal')->placeholder('0.00')
            ->disabled(! $canPrice)
            ->suffixAction(Action::make('stopSelling'.$row['id'])->icon('heroicon-m-trash')->color('danger')->tooltip('Stop selling this variant')->visible($canRemove)
                ->requiresConfirmation()->modalDescription('Stop selling this variant in this contract? Its contract price is removed with it.')
                ->action(fn () => $this->stopSellingVariant($row['id'])))
            ->hintIcon('heroicon-o-information-circle', tooltip: ($row['base'] === null ? 'No base price.' : 'Base price '.$row['base'].'.').' Contract price in dollars, up to two decimals. A blank box leaves the price as it is.'), $see ? $this->soldVariants() : []);

        return [
            Group::make([
                View::make('filament.staff.contract-builder.step-products')->viewData(fn (): array => $this->productsView()),
                Grid::make(['default' => 1, 'md' => 2])->statePath('prices')->schema($inputs),
            ])->id('details-products'),
        ];
    }

    /**
     * The contract's sold variants, at most PRICE_ROWS, by product. The ids come from the contract's own selection (contract scope), never
     * from the browser.
     *
     * @return list<array{id: int, product: string, variant: string, base: string|null, price: int|null}>
     */
    private function soldVariants(): array
    {
        $overview = app(ContractCatalogueWrites::class)->overview($this->openContract());
        $variants = ProductVariant::query()->whereHas('product')->with('product')->whereKey(array_keys($overview['variants']))->orderBy('product_id')->orderBy('id')->limit(self::PRICE_ROWS)->get();

        return $variants->map(fn (ProductVariant $variant): array => [
            'id' => (int) $variant->getKey(),
            'product' => (string) (($variant->product instanceof Product ? $variant->product->translateAttribute('name') : null) ?: 'Product '.$variant->product_id),
            'variant' => (string) ($variant->sku ?: 'No SKU').($variant->getOption() !== '' ? ' ('.$variant->getOption().')' : ''),
            'base' => ($cents = $variant->basePriceCents()) === null ? null : Cents::format($cents),
            'price' => $overview['prices'][$variant->getKey()] ?? null,
        ])->all();
    }

    /**
     * What the price boxes hold: each sold variant's stored price in dollars, or empty.
     *
     * @return array<int, string>
     */
    private function priceState(): array
    {
        $state = [];

        foreach (self::permits('ViewAny:ContractCatalogue') ? $this->soldVariants() : [] as $row) {
            $state[(string) $row['id']] = $row['price'] === null ? '' : Cents::decimal($row['price']);
        }

        return $state;
    }

    /**
     * Saves the prices typed on the Products and prices step. The browser sends dollars as text for ids; only the ids the contract sells
     * are read, each is parsed to integer cents here, and the change goes through the catalogue's own grid save (one transaction, each
     * price audited with its before and after, refused if someone else changed the price meanwhile). A blank box changes nothing.
     */
    private function storePrices(): void
    {
        abort_unless(self::permits('ViewAny:ContractCatalogue') && self::permits('Update:ContractPrice'), 403);
        $contract = $this->openContract();
        $writes = app(ContractCatalogueWrites::class);
        $overview = $writes->overview($contract);
        $typed = (array) ($this->getSchema('form')?->getRawState()['prices'] ?? []);
        $rows = [];

        foreach (array_keys($overview['variants']) as $variantId) {
            $text = trim((string) ($typed[(string) $variantId] ?? ''));

            if ($text === '') {
                continue;
            }

            try {
                $cents = ContractPriceGridInput::price($text);
            } catch (ValidationException $invalid) {
                $this->addError("data.prices.{$variantId}", (string) collect($invalid->errors())->flatten()->first());

                throw $invalid;
            }

            $before = $overview['prices'][$variantId] ?? null;
            $cents === $before || $rows[$variantId] = ['wasSold' => true, 'before' => $before, 'sell' => true, 'price' => $cents];
        }

        $rows === [] || $writes->saveGrid($contract, $rows, $this->productChangeReason('Prices set in the contract builder'));
        $state = (array) $this->getSchema('form')?->getRawState();
        $state['prices'] = $this->priceState();
        $this->getSchema('form')?->fill($state);
    }

    /**
     * A contract is not complete without its product selection block, and the block holds nothing: the products themselves are in the
     * catalogue. So once the contract sells a product, the block is stored (through ContractParts::save: the lock, the permission check,
     * the rules and the audit rows of a normal edit). Does nothing when the block is there already, or the contract sells nothing yet.
     */
    protected function ensureProductsBlock(): void
    {
        $part = ContractPartName::ProductsPrices;
        $stored = $this->storedParts()[$part->value] ?? [];

        if (! self::permits(ContractParts::UPDATE_PERMISSION) || in_array('products', array_column($stored, 'type'), true) || ! ContractProduct::query()->exists()) {
            return;
        }

        $parts = app(ContractParts::class);
        $parts->save($part, [...$stored, ['type' => 'products', 'key' => null, 'data' => []]], $this->staff(), $parts->token($part));
        $this->loaded[$part->value] = $parts->token($part);
    }

    /** The "Add products" button of the Products and prices step: picks products from the catalogue (ContractCatalogueWrites::addProducts). */
    public function addContractProductsAction(): Action
    {
        return Action::make('addContractProducts')
            ->label('Add products')->icon('heroicon-m-plus')
            ->authorize(fn (): bool => self::permits('ViewAny:ContractCatalogue') && self::permits('Update:ContractProduct'))
            ->modalHeading('Add products to this contract')
            ->modalSubmitActionLabel('Add products')
            ->schema([
                Select::make('products')->label('Products')->multiple()->searchable()->required()
                    ->hintIcon('heroicon-o-information-circle', 'Every variant of a product you pick is added. Then set each price in the step. Products already in the contract stay as they are.')
                    ->getSearchResultsUsing(fn (string $search): array => app(ContractCatalogueWrites::class)->productChoices($search))
                    ->getOptionLabelsUsing(fn (array $values): array => app(ContractCatalogueWrites::class)->productChoices('', array_map('intval', $values))),
            ])
            ->action(function (array $data): void {
                $this->enterContract();
                $added = Outcome::run(function () use ($data): void {
                    app(ContractCatalogueWrites::class)->addProducts($this->openContract(), (array) $data['products'], $this->productChangeReason('Added in the contract builder'));
                    $this->ensureProductsBlock();
                }, 'Products added');

                if ($added) {
                    $state = (array) $this->getSchema('form')?->getRawState();
                    $state['prices'] = $this->priceState();
                    $this->getSchema('form')?->fill($state);
                }
            });
    }

    /** "Stop selling" on one variant of the Products and prices step: the catalogue's own change (its price goes with it, audited). */
    public function stopSellingVariant(int $variantId): void
    {
        abort_unless(self::permits('ViewAny:ContractCatalogue') && self::permits('Update:ContractProduct'), 403);
        $this->enterContract();
        $variant = ProductVariant::query()->whereHas('product')->find($variantId) ?? abort(404);
        abort_unless(array_key_exists($variantId, app(ContractCatalogueWrites::class)->overview($this->openContract())['variants']), 404);

        Outcome::run(fn () => app(ContractCatalogueWrites::class)->changeVariant($this->openContract(), $variant, false, $this->productChangeReason('Stopped selling in the contract builder')), 'No longer sold in this contract');
        $state = (array) $this->getSchema('form')?->getRawState();
        $state['prices'] = $this->priceState();
        $this->getSchema('form')?->fill($state);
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
