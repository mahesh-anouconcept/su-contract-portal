<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\ContractEngine\CanvasLayout;
use App\ContractEngine\Components\CanvasBoard;
use App\ContractEngine\Components\CanvasEdits;
use App\ContractEngine\Components\DerivedCards;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Exceptions\Refusal;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Support\ContractContext;
use Closure;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * The Blueprint (`/admin/contracts/{slug}/blueprint`): one free canvas for one contract (the approved mock, "This contract").
 * Components are cards. Staff drag them on, move them, add fields and answer plain questions; the dashed lines draw themselves.
 *
 * Safety:
 * - The contract id is locked and the contract context is set on every request, before any record loads.
 *   A contract the person may not see is a 404.
 * - The browser sends ids (a card key, a field key or a derived `tmp:<n>` reference) and plain answers only. Every change
 *   is worked out here on a copy of the stored parts (CanvasEdits) and saved through ContractParts::saveMany(), which
 *   re-checks "Update contracts", the stale tokens, the rules and the answers between cards under the contract lock.
 * - The screen keeps only the part tokens it loaded (locked). A part someone else changed is refused with a plain message.
 * - Undo is kept on the server (the session), never trusted from the browser, and re-saves the earlier state the same way.
 */
class ContractBlueprint extends Page
{
    public const STALE = 'Someone else changed this contract. Reload to see their change.';

    private const UNDO_STEPS = 50;

    /**
     * What each part held when this screen last read it (ContractParts::token).
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $loaded = [];

    #[Locked]
    public int $contractId = 0;

    protected static string $layout = 'filament.staff.layouts.focus';

    protected static ?string $slug = 'contracts/blueprint';

    protected static ?string $title = 'Blueprint';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/blueprint';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-blueprint';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    /**
     * May this person edit the contract's basics (client, dates, help contact) and end a contract on a later date?
     * Exactly the check the old contract builder made, moved here when the Blueprint replaced it.
     */
    public static function canEditBasics(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    /**
     * The Blueprint's address for a contract, with where to look first: `?focus=<part>` opens that part's card, `?basics=dates` opens Contract basics.
     */
    public static function urlFor(string $slug, ?string $focus = null, ?string $basics = null): string
    {
        return static::getUrl(['contract' => $slug, ...($focus === null ? [] : ['focus' => $focus]), ...($basics === null ? [] : ['basics' => $basics])]);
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
        return [ContractList::getUrl() => 'Contracts', $this->contract()->name];
    }

    public function getHeader(): ?ViewContract
    {
        return null;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.staff.blueprint.canvas')->viewData(fn (): array => [
                'board' => $this->board(),
                'contractName' => $this->contract()->name,
                'exitUrl' => ContractHub::canAccess() ? ContractHub::getUrl(['contract' => $this->contract()->slug, 'tab' => 'blueprint']) : ContractList::getUrl(),
                'focus' => ContractPartName::tryFrom((string) request()->query('focus'))?->value,
                'stale' => self::STALE,
            ]),
        ]);
    }

    // ---- what the screen shows ----

    /**
     * Everything the canvas draws, from what is stored now. Cards for blocks saved before BP2 are derived here, never stored by a read.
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
            $this->undoStack() !== [],
        );
    }

    // ---- changes: each one is worked out on a copy of the stored parts, then saved through saveMany ----

    /**
     * Puts a ready-made component on the canvas. With no position it goes to the next free place (the keyboard way).
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function addComponent(string $component, ?int $x = null, ?int $y = null): array
    {
        return $this->change(fn (CanvasEdits $edits): string => $edits->addComponent($component, $x, $y), fn (string $name): string => "Added “{$name}” to this contract");
    }

    /**
     * "+ New component": a card for this contract only.
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function addCard(string $name, ?int $x = null, ?int $y = null): array
    {
        return $this->change(fn (CanvasEdits $edits): string => $edits->addCard($name, $x, $y), fn (string $name): string => "Created “{$name}”. Drag fields into it.");
    }

    /**
     * Adds a field to a card (no field id), or changes one.
     *
     * @param  array<string, mixed>  $input  type, label, mode, choices, source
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
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function removeCard(string $card): array
    {
        return $this->change(fn (CanvasEdits $edits): string => $edits->removeCard($card), fn (string $name): string => "Removed “{$name}” from this contract");
    }

    /**
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function moveCard(string $card, int $x, int $y): array
    {
        return $this->change(function (CanvasEdits $edits) use ($card, $x, $y): string {
            $edits->moveCard($card, $x, $y);

            return '';
        }, fn (): string => 'Saved');
    }

    /**
     * Takes back the last change by saving the state before it, through the same path and with this screen's tokens. If someone else
     * changed the part since, the save is refused like any other.
     *
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    public function undo(): array
    {
        $this->requireUpdate();
        $this->enterContract();
        $stack = $this->undoStack();
        $step = array_pop($stack);

        if ($step === null) {
            return $this->answer(false, 'Nothing to undo');
        }

        $stored = $this->storedParts();
        $positions = app(CanvasLayout::class)->read();
        $edits = new CanvasEdits($stored, $positions, CanvasEdits::highestRef($stored) + 1);
        $edits->restore($step['parts'], $step['positions']);

        return $this->commit($edits, $stored, [], $positions, 'Undone', $stack);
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
        $stored = $this->storedParts();
        $derived = app(DerivedCards::class)->for($stored);
        $positions = [...app(CanvasLayout::class)->read(), ...$derived['layout']];
        $work = self::withDerived($stored, $derived['blocks']);

        try {
            $make(new CanvasEdits($work, $positions, CanvasEdits::highestRef($work) + 1));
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

        $edits = new CanvasEdits($work, $positions, CanvasEdits::highestRef($work) + 1, $alias);

        try {
            $name = $make($edits);
        } catch (Refusal $refused) {
            return $this->answer(false, $refused->getMessage());
        }

        return $this->commit($edits, $stored, [], $positions, $done($name));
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
     * Saves the edits through saveMany and remembers how to undo them.
     *
     * @param  array<string, list<array<string, mixed>>>  $stored  the parts as stored before the change
     * @param  list<string>  $alsoStore  parts that hold derived cards: the first change stores them
     * @param  array<string, array{x: int, y: int}>  $positions  where the cards sat before the change
     * @param  list<array{parts: array<string, mixed>, positions: array<string, mixed>}>|null  $undone  the undo stack after this save (an undo pops one); null pushes this change
     * @param  array<string, array{x: int, y: int}>  $derivedLayout
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    private function commit(CanvasEdits $edits, array $stored, array $alsoStore, array $positions, string $message, ?array $undone = null, array $derivedLayout = []): array
    {
        $by = $this->staff();
        $parts = array_values(array_unique([...$edits->touched(), ...$alsoStore]));
        $changes = [];

        foreach (ContractPartName::cases() as $name) {
            if (in_array($name->value, $parts, true)) {
                $changes[$name->value] = [$edits->parts()[$name->value] ?? [], $this->loaded[$name->value] ?? ''];
            }
        }

        $before = [];

        foreach ($parts as $part) {
            $before[$part] = $stored[$part] ?? [];
        }

        try {
            app(ContractParts::class)->saveMany($changes, [...$derivedLayout, ...$edits->layout()], $by);
        } catch (ValidationException $invalid) {
            return $this->answer(false, (string) collect($invalid->errors())->flatten()->first());
        } catch (Refusal|AuthorizationException $refused) {
            return $this->answer(false, str_starts_with($refused->getMessage(), 'Someone else changed') ? self::STALE : $refused->getMessage());
        }

        $this->loaded = $this->tokens();
        $stack = $undone ?? [...$this->undoStack(), ['parts' => $before, 'positions' => array_intersect_key($positions, array_flip($edits->affected()))]];
        $this->rememberUndo(array_slice($stack, -self::UNDO_STEPS));

        return $this->answer(true, $message);
    }

    /**
     * @return array{ok: bool, message: string, board: array<string, mixed>}
     */
    private function answer(bool $ok, string $message): array
    {
        // The canvas holds the answer; the page itself needs no new render.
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

    /**
     * @return list<array{parts: array<string, list<array<string, mixed>>>, positions: array<string, array{x: int, y: int}>}>
     */
    private function undoStack(): array
    {
        return (array) session()->get($this->undoKey(), []);
    }

    /**
     * @param  list<array<string, mixed>>  $stack
     */
    private function rememberUndo(array $stack): void
    {
        session()->put($this->undoKey(), $stack);
    }

    private function undoKey(): string
    {
        return 'blueprint.undo.'.$this->contractId.'.'.($this->staff()->getKey());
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
