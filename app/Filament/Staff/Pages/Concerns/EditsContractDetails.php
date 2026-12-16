<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Blocks\ContractDatesBlock;
use App\ContractEngine\Blocks\CustomFieldsBlock;
use App\ContractEngine\Blocks\ProductsBlock;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractCatalogue;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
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
    /** @var array<string, mixed>|null the form state: one entry for each block type, its values */
    public ?array $data = [];

    public function form(Schema $schema): Schema
    {
        $canEdit = self::permits(ContractParts::UPDATE_PERMISSION);
        $sections = [];
        $open = $this->tab === ContractBlueprint::DETAILS && $this->contractId !== 0;
        $open && $this->enterContract(); // Filament builds the form before mount and hydrate have run

        $step = $open ? $this->currentDetailStep() : null;

        foreach ($step === null ? [] : $step['entries'] as $entry) {
            $block = $entry['block'];
            $type = $entry['type'];

            $sections[] = Section::make($entry['title'])
                ->id('details-'.$type)
                ->description($block->description())
                ->statePath($type)
                ->schema([
                    ...($block instanceof ContractDatesBlock ? [$this->startLine()] : []),
                    ...$block->fields(),
                    ...($block instanceof ProductsBlock ? [$this->catalogueLink()] : []),
                ])
                ->disabled(! $canEdit);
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
     * its reason and keeps the step open; the cards saved before it stay saved.
     */
    public function saveStep(): void
    {
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
        $this->enterContract();
        $step = $this->currentDetailStep();
        abort_if($step === null, 404);

        $this->resetErrorBag();
        $editable = array_filter($step['entries'], fn (array $entry): bool => $entry['block']->rules() !== []);
        $saved = Outcome::run(function () use ($editable): void {
            foreach ($editable as $entry) {
                $this->storeCard($entry);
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
        $values = (array) ($this->getSchema('form')?->getRawState()[$type] ?? []);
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
     * Structure is the step of the same name here. A step is done when the
     * Go live check finds nothing missing in any of its field groups
     * and each of its cards has been saved at least once.
     *
     * @return list<array{key: string, label: string, entries: list<array{type: string, part: ContractPartName, title: string, block: Block, stage: string}>, done: bool}>
     */
    protected function detailSteps(): array
    {
        $missing = collect(app(GoLiveChecklist::class)->items())->pluck('group')->all();
        $stored = $this->storedBlocks();
        $steps = [];

        foreach ($this->detailEntries() as $entry) {
            $unsaved = $entry['block']->rules() !== [] && ! isset($stored[$entry['type']]);
            $steps[] = ['key' => $entry['type'], 'label' => $entry['title'], 'entries' => [$entry], 'done' => ! in_array($entry['title'], $missing, true) && ! $unsaved];
        }

        return $steps;
    }

    /**
     * The open step: the one in the address (`?step=`), or the first. Filament builds the form before mount, so the address is read
     * here too.
     *
     * @return array{key: string, label: string, entries: list<array{type: string, part: ContractPartName, title: string, block: Block, stage: string}>, done: bool}|null
     */
    protected function currentDetailStep(): ?array
    {
        $steps = $this->detailSteps();
        $wanted = $this->step !== '' ? $this->step : (string) request()->query('step', '');

        return collect($steps)->firstWhere('key', $wanted) ?? ($steps[0] ?? null);
    }

    /** When orders open: the first version's start on a live contract; on a draft it is chosen in the Go live dialog. */
    private function startLine(): Text
    {
        $first = ContractVersion::query()->where('contract_id', $this->contractId)->orderBy('effective_from')->value('effective_from');
        $text = $first === null
            ? 'Orders open on the start date you choose when you press Go live.'
            : 'Orders opened on '.CarbonImmutable::parse($first)->timezone('Australia/Sydney')->format('d/m/Y').', when the contract went live.';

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

    /** How many field groups of this contract have no values to fill in here (the ones people made themselves). */
    protected function ownGroups(): int
    {
        return count(array_filter($this->board()['cards'], fn (array $card): bool => (ComponentCatalogue::find($card['component'])['block'] ?? null) === null));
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
