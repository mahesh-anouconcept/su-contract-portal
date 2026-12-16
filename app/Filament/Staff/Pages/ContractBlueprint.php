<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\ContractEngine\BlockLibrary;
use App\ContractEngine\CanvasLayout;
use App\ContractEngine\Components\CanvasBoard;
use App\ContractEngine\Components\CanvasEdits;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\Components\DerivedCards;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\StaffActor;
use App\Enums\ContractPartName;
use App\Exceptions\Refusal;
use App\Filament\Staff\Support\HasBuilderShell;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\LibraryBlock;
use App\Support\ContractContext;
use Closure;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * The contract page of the Contract builder (`/admin/contract-builder/{slug}`), in the owner-approved Strapi layout: the contract's
 * components in order, each with a drag handle, an edit pencil and a trash can, and one "+ Add a component". There is no data entry
 * here: the values come later, in the Fill step.
 *
 * Safety:
 * - The contract id is locked and the contract context is set on every request, before any record loads.
 *   A contract the person may not see is a 404.
 * - The browser sends ids (a card key, a field key or a derived `tmp:<n>` reference) and plain answers only. Every change
 *   is worked out here on a copy of the stored parts (CanvasEdits) and saved through ContractParts::saveMany(), which
 *   re-checks "Update contracts", the stale tokens, the rules and the answers between components under the contract lock.
 * - The screen keeps only the part tokens it loaded (locked). A part someone else changed is refused with a plain message.
 */
class ContractBlueprint extends Page
{
    use HasBuilderShell;

    public const STALE = 'Someone else changed this contract. Reload to see their change.';

    /**
     * What each part held when this screen last read it (ContractParts::token).
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $loaded = [];

    #[Locked]
    public int $contractId = 0;

    protected static ?string $slug = 'contracts/blueprint';

    protected static ?string $title = 'Contract builder';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contract-builder/{contract}';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-blueprint';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    /**
     * The builder's address for a contract. `?focus=<part>` is where the set-up and publish messages point a person to; the contract page shows every component.
     */
    public static function urlFor(string $slug, ?string $focus = null): string
    {
        return static::getUrl(['contract' => $slug, ...($focus === null ? [] : ['focus' => $focus])]);
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
    }

    public function mount(string $contract): void
    {
        $found = StaffContracts::findBySlug($contract);
        abort_if($found === null, 404);

        $this->contractId = $found->id;
        $this->enterContract();
        $this->loaded = $this->tokens();
    }

    public function hydrate(): void
    {
        $this->enterContract();
    }

    public function getTitle(): string
    {
        return $this->contract()->name;
    }

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getHeading(): string
    {
        return '';
    }

    public function getHeader(): ?ViewContract
    {
        return null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.staff.contract-builder.contract')->viewData(fn (): array => [
                'shell' => $this->shell(),
                'slug' => $this->contract()->slug,
                'board' => $this->board(),
                'contractName' => $this->contract()->name,
                'canRename' => self::permits(ContractParts::UPDATE_PERMISSION),
                'componentNames' => array_values(app(ComponentLibrary::class)->names()),
                'stale' => self::STALE,
            ]),
        ]);
    }

    // ---- what the screen shows ----

    /**
     * Everything the page draws, from what is stored now. Cards for blocks saved before BP2 are derived here, never stored by a read.
     *
     * @return array<string, mixed>
     */
    public function board(): array
    {
        $stored = $this->storedParts();
        $derived = app(DerivedCards::class)->for($stored);

        return CanvasBoard::build(
            self::withDerived($stored, $derived['blocks']),
            [...app(CanvasLayout::class)->read(), ...$derived['layout']],
            self::permits(ContractParts::UPDATE_PERMISSION),
            app(ComponentLibrary::class)->all(),
        );
    }

    // ---- changes: each one is worked out on a copy of the stored parts, then saved through saveMany ----

    /**
     * Adds a library component to the end of the contract. `c:<key>` is a ready-made component, `l:<slug>` one of the library's own.
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function addComponent(string $ref): array
    {
        return $this->change(function (CanvasEdits $edits) use ($ref): string {
            $library = app(ComponentLibrary::class);

            if (str_starts_with($ref, 'c:')) {
                $key = substr($ref, 2);

                return $edits->addComponent($key, $library->extras($key));
            }

            $block = str_starts_with($ref, 'l:') ? LibraryBlock::query()->where('slug', substr($ref, 2))->whereNull('component')->first() : null;

            if ($block === null) {
                throw new ContractRulesRefused('That component isn’t in the library.');
            }

            return $edits->addEntry(app(BlockLibrary::class)->entry($block));
        }, fn (string $name): string => "Added “{$name}” to this contract");
    }

    /**
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function renameCard(string $card, string $name): array
    {
        return $this->change(fn (CanvasEdits $edits): string => $edits->renameCard($card, $name), fn (string $name): string => "Renamed to “{$name}”");
    }

    /**
     * Adds a field to a component (no field id), or changes one.
     *
     * @param  array<string, mixed>  $input  type, label, required, unique, private, settings, mode, choices, source
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function saveField(string $card, ?string $field, array $input): array
    {
        $new = $field === null || $field === '';

        return $this->change(fn (CanvasEdits $edits): string => $edits->saveField($card, $field, $input), fn (string $label): string => $new ? "Added “{$label}”, for this contract only" : "Saved “{$label}”");
    }

    /**
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function removeField(string $card, string $field): array
    {
        return $this->change(fn (CanvasEdits $edits): string => $edits->removeField($card, $field), fn (string $label): string => "Removed “{$label}”");
    }

    /**
     * @param  list<string>  $ids  every field of the component, in the new order
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function reorderFields(string $card, array $ids): array
    {
        return $this->change(function (CanvasEdits $edits) use ($card, $ids): string {
            $edits->reorderFields($card, array_map('strval', $ids));

            return '';
        }, fn (): string => 'Saved');
    }

    /**
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function removeCard(string $card): array
    {
        return $this->change(fn (CanvasEdits $edits): string => $edits->removeCard($card), fn (string $name): string => "Removed “{$name}” from this contract");
    }

    /**
     * @param  list<string>  $ids  every component of the contract, in the new order
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function reorder(array $ids): array
    {
        return $this->change(function (CanvasEdits $edits) use ($ids): string {
            $edits->reorder(array_map('strval', $ids));

            return '';
        }, fn (): string => 'Saved');
    }

    /**
     * Renames the contract (its address stays as it is).
     *
     * @return array{ok: bool, message: string, name: string}
     */
    public function renameContract(string $name): array
    {
        $this->requireUpdate();
        $this->enterContract();
        $name = trim((string) preg_replace('/\p{Cc}/u', '', $name));

        if ($name === '' || mb_strlen($name) > 100) {
            return ['ok' => false, 'message' => 'Give the contract a name of up to 100 characters.', 'name' => $this->contract()->name];
        }

        try {
            StaffActor::require($this->staff(), ContractParts::UPDATE_PERMISSION);
            $contract = StaffContracts::query()->findOrFail($this->contractId);
            $contract->fill(['name' => $name])->save();
            app(ContractContext::class)->set($contract);
        } catch (Refusal|AuthorizationException $refused) {
            return ['ok' => false, 'message' => $refused->getMessage(), 'name' => $this->contract()->name];
        }

        return ['ok' => true, 'message' => 'Saved', 'name' => $name];
    }

    /**
     * Throws away what this screen holds and reads the contract again.
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function reload(): array
    {
        $this->enterContract();
        $this->loaded = $this->tokens();

        return $this->answer(true, '');
    }

    // ---- helpers ----

    /**
     * One change: the stored parts and the derived cards are copied, the change is made on the copy, and the result is saved.
     *
     * @param  Closure(CanvasEdits): string  $make  makes the change and names what it touched
     * @param  Closure(string): string  $done  the message for a saved change
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    private function change(Closure $make, Closure $done): array
    {
        $this->requireUpdate();
        $this->enterContract();
        $names = app(ComponentLibrary::class)->names();
        $stored = $this->storedParts();
        $derived = app(DerivedCards::class)->for($stored);
        $positions = [...app(CanvasLayout::class)->read(), ...$derived['layout']];
        $work = self::withDerived($stored, $derived['blocks']);

        try {
            $make(new CanvasEdits($work, $positions, CanvasEdits::highestRef($work) + 1, [], $names));
        } catch (Refusal $refused) {
            return $this->answer(false, $refused->getMessage());
        }

        // The first change by an editor stores the derived cards, then makes the change on the stored cards (so a field added to a
        // ready-made card counts as the contract's own). The change names a derived card by its reference, which is mapped to its key.
        $alias = [];

        if ($derived['blocks'] !== []) {
            $alias = $this->storeDerived($stored, $derived);

            if (! is_array($alias)) {
                return $this->answer(false, $alias);
            }

            $stored = $this->storedParts();
            $positions = app(CanvasLayout::class)->read();
            $work = $stored;
        }

        $edits = new CanvasEdits($work, $positions, CanvasEdits::highestRef($work) + 1, $alias, $names);

        try {
            $name = $make($edits);
        } catch (Refusal $refused) {
            return $this->answer(false, $refused->getMessage());
        }

        return $this->commit($edits, $done($name));
    }
    /**
     * Stores the cards derived for a contract saved before BP2, with their places, in one save.
     *
     * @param  array<string, list<array<string, mixed>>>  $stored
     * @param  array{blocks: array<string, list<array<string, mixed>>>, layout: array<string, array{x: int, y: int}>}  $derived
     * @return array<string, string>|string the reference => key map, or the reason it was not saved
     */
    private function storeDerived(array $stored, array $derived): array|string
    {
        $changes = [];

        foreach ($derived['blocks'] as $part => $cards) {
            $changes[$part] = [[...($stored[$part] ?? []), ...$cards], $this->loaded[$part] ?? ''];
        }

        try {
            $saved = app(ContractParts::class)->saveMany($changes, $derived['layout'], $this->staff());
        } catch (ValidationException $invalid) {
            return (string) collect($invalid->errors())->flatten()->first();
        } catch (Refusal|AuthorizationException $refused) {
            return str_starts_with($refused->getMessage(), 'Someone else changed') ? self::STALE : $refused->getMessage();
        }

        $alias = [];

        foreach ($derived['blocks'] as $part => $cards) {
            $offset = count($stored[$part] ?? []);

            foreach ($cards as $at => $card) {
                $now = $saved[$part]->blocks[$offset + $at];
                $alias[$card['ref']] = $now['key'];

                foreach ($card['data']['fields'] as $row => $field) {
                    $alias[$field['ref']] = $now['data']['fields'][$row]['key'];
                }
            }
        }

        $this->loaded = $this->tokens();

        return $alias;
    }

    /**
     * Saves the edits through saveMany (the parts they touched, and the order).
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    private function commit(CanvasEdits $edits, string $message): array
    {
        $changes = [];

        foreach (ContractPartName::cases() as $name) {
            if (in_array($name->value, $edits->touched(), true)) {
                $changes[$name->value] = [$edits->parts()[$name->value] ?? [], $this->loaded[$name->value] ?? ''];
            }
        }

        try {
            app(ContractParts::class)->saveMany($changes, $edits->layout(), $this->staff());
        } catch (ValidationException $invalid) {
            return $this->answer(false, (string) collect($invalid->errors())->flatten()->first());
        } catch (Refusal|AuthorizationException $refused) {
            return $this->answer(false, str_starts_with($refused->getMessage(), 'Someone else changed') ? self::STALE : $refused->getMessage());
        }

        $this->loaded = $this->tokens();

        return $this->answer(true, $message);
    }

    /**
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    private function answer(bool $ok, string $message): array
    {
        // The page holds the answer; it needs no new render.
        $this->skipRender();

        return ['ok' => $ok, 'message' => $message, 'board' => $this->board()];
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $stored
     * @param  array<string, list<array<string, mixed>>>  $derived
     * @return array<string, list<array<string, mixed>>>
     */
    private static function withDerived(array $stored, array $derived): array
    {
        foreach ($derived as $part => $cards) {
            $stored[$part] = [...($stored[$part] ?? []), ...$cards];
        }

        return $stored;
    }

    /**
     * The stored blocks of every part of this contract (read fresh each time).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function storedParts(): array
    {
        return array_map(fn (ContractPart $part): array => $part->blocks, app(ContractParts::class)->all());
    }

    /** @return array<string, string> */
    private function tokens(): array
    {
        $parts = app(ContractParts::class);

        return array_combine(ContractPartName::values(), array_map(fn (ContractPartName $name): string => $parts->token($name), ContractPartName::cases()));
    }

    private function requireUpdate(): void
    {
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
    }

    private function staff(): Staff
    {
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff, 403);

        return $by;
    }

    private function contract(): Contract
    {
        return app(ContractContext::class)->contract();
    }

    private function enterContract(): void
    {
        // Checked on every request: a contract the person may no longer see is a 404.
        $contract = StaffContracts::query()->findOrFail($this->contractId);
        app(ContractContext::class)->set($contract);
    }
}
