<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Auth\StaffContracts;
use App\ContractEngine\CanvasLayout;
use App\ContractEngine\Components\CanvasEdits;
use App\ContractEngine\Components\ComponentLibrary;
use App\ContractEngine\Components\ContractBoards;
use App\ContractEngine\Components\FieldGroupControls;
use App\ContractEngine\Components\StructureCode;
use App\ContractEngine\ContractParts;
use App\Enums\ContractPartName;
use App\Exceptions\Refusal;
use App\Support\ContractContext;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * Changes to a contract's board, shared by the Contract page and the Relationships page. Each change is worked out on a copy of the
 * stored parts (CanvasEdits) and saved through ContractParts::saveMany(), which re-checks "Update contracts", the stale tokens, the
 * rules and the answers between components under the contract lock. The host sets `contractId` (a contract the person may see) and
 * answers with `answer()`.
 */
trait EditsContractBoard
{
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

    /**
     * @return array<string, mixed>
     */
    abstract private function answer(bool $ok, string $message): array;

    /**
     * Step 1 of every structural change: checks the person's one-time code now. A wrong code changes nothing and no form opens.
     * The right to make one change is kept on the server for this person and this contract, and the change itself spends it.
     *
     * @return array{ok: bool, message: string}
     */
    public function verifyStructureCode(string $code): array
    {
        $this->requireUpdate();
        $this->enterContract();
        $this->skipRender();

        try {
            app(StructureCode::class)->verify($this->contractId, $code);
        } catch (Refusal $refused) {
            return ['ok' => false, 'message' => $refused->getMessage()];
        }

        return ['ok' => true, 'message' => ''];
    }

    /** The person cancelled after step 1: the verified code is thrown away, so it cannot serve a later change. */
    public function discardStructureCode(): void
    {
        $this->requireUpdate();
        $this->enterContract();
        $this->skipRender();
        app(StructureCode::class)->release($this->contractId);
    }

    /**
     * One change: the stored parts and the derived cards are copied, the change is made on the copy, and the result is saved.
     *
     * @param  Closure(CanvasEdits): string  $make  makes the change and names what it touched
     * @param  Closure(string): string  $done  the message for a saved change
     * @param  bool  $needsCode  a structural change: it also needs a fresh one-time code (`$code`), spent once the change is known to be allowed
     * @return array<string, mixed>
     */
    protected function change(Closure $make, Closure $done, bool $needsCode = false, ?string $code = null): array
    {
        $this->requireUpdate();
        $this->enterContract();
        $names = app(ComponentLibrary::class)->names();
        $optional = app(FieldGroupControls::class)->optionalComponents();
        $stored = $this->storedParts();
        $derived = app(ContractBoards::class)->derived($stored);
        $positions = [...app(CanvasLayout::class)->read(), ...$derived['layout']];
        $work = ContractBoards::merge($stored, $derived['blocks']);

        try {
            $make(new CanvasEdits($work, $positions, CanvasEdits::highestRef($work) + 1, [], $names, $optional, self::permits(FieldGroupControls::PERMISSION)));
        } catch (Refusal $refused) {
            return $this->answer(false, $refused->getMessage());
        }

        if ($needsCode) {
            try {
                app(StructureCode::class)->spend($this->contractId, $code);
            } catch (Refusal $refused) {
                return $this->answer(false, $refused->getMessage());
            }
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

        $edits = new CanvasEdits($work, $positions, CanvasEdits::highestRef($work) + 1, $alias, $names, $optional, self::permits(FieldGroupControls::PERMISSION));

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
    protected function storeDerived(array $stored, array $derived): array|string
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
     * @return array<string, mixed>
     */
    protected function commit(CanvasEdits $edits, string $message): array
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
     * @return array<string, list<array<string, mixed>>>
     */
    private function storedParts(): array
    {
        return app(ContractBoards::class)->stored();
    }

    /** @return array<string, string> */
    private function tokens(): array
    {
        $parts = app(ContractParts::class);

        return array_combine(ContractPartName::values(), array_map(fn (ContractPartName $name): string => $parts->token($name), ContractPartName::cases()));
    }

    protected function requireUpdate(): void
    {
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
    }

    protected function staff(): Staff
    {
        $by = Filament::auth()->user();
        abort_unless($by instanceof Staff, 403);

        return $by;
    }

    protected function enterContract(): void
    {
        // Checked on every request: a contract the person may no longer see is a 404.
        $contract = StaffContracts::query()->findOrFail($this->contractId);
        app(ContractContext::class)->set($contract);
    }
}
