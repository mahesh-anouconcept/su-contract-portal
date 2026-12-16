<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\ContractEngine\Blocks\Block;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Blocks\CustomFieldsBlock;
use App\ContractEngine\Blocks\ProductsBlock;
use App\ContractEngine\Components\ComponentCatalogue;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\ContractBlueprint;
use App\Filament\Staff\Pages\ContractCatalogue;
use App\Models\ContractPart;
use Filament\Actions\Action;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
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

        foreach ($open ? $this->detailEntries() : [] as $entry) {
            $block = $entry['block'];
            $type = $entry['type'];
            $editable = $block->rules() !== [];

            $sections[] = Section::make($entry['title'])
                ->id('details-'.$type)
                ->description($block->description())
                ->statePath($type)
                ->schema([
                    ...$block->fields(),
                    ...($block instanceof ProductsBlock ? [$this->catalogueLink()] : []),
                    Actions::make([
                        Action::make('save_'.$type)->label('Save')->icon('heroicon-m-check')->action(fn () => $this->saveDetails($type)),
                    ])->visible($canEdit && $editable),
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

        $this->resetErrorBag();
        $parts = app(ContractParts::class);
        $saved = Outcome::run(function () use ($parts, $part, $given, $type, $entry, $values): void {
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
        }, "{$entry['title']} saved");

        if ($saved) {
            $this->loaded[$part->value] = $parts->token($part);
            $this->resetErrorBag();
            $this->getSchema('form')?->fill([...(array) $this->getSchema('form')->getRawState(), $type => $this->storedBlocks()[$type]['data'] ?? []]);
        }
    }

    /**
     * One entry for each field group that holds engine values, in the Structure tab's order, then any stored engine block that has no
     * field group. A field group you made yourself has no engine values here, so it is left out (see `ownGroups()`).
     *
     * @return list<array{type: string, part: ContractPartName, title: string, block: Block}>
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
                $block instanceof Block && $entries[$type] = ['type' => $type, 'part' => $definition['part'], 'title' => (string) $card['name'], 'block' => $block];
            }
        }

        foreach ($this->storedParts() as $part => $blocks) {
            foreach ($blocks as $stored) {
                $block = ContractPartName::tryFrom($part) === null ? null : ($registry->forPart(ContractPartName::from($part))[$stored['type']] ?? null);

                if ($block instanceof Block && ! $block instanceof BlueprintBlock && ! $block instanceof CustomFieldsBlock && ! isset($entries[$stored['type']])) {
                    $entries[$stored['type']] = ['type' => $stored['type'], 'part' => ContractPartName::from($part), 'title' => $block->label(), 'block' => $block];
                }
            }
        }

        return array_values($entries);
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
