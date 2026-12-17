<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffRoles;
use App\ContractEngine\ContractParts;
use App\ContractEngine\Guided\GuidedContract;
use App\ContractEngine\Guided\GuidedTree;
use App\ContractEngine\NewContract;
use App\Filament\Outcome;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Lunar\Admin\Models\Staff;

/**
 * New contract (`/admin/contracts/new`), plan 1a and 1c: three starts (answer a few questions, copy another contract, start blank) and the
 * assistant that asks one question at a time and builds the draft from the answers (GuidedContract). The tree, its skip rules and its
 * replies live in GuidedTree; every answer is checked on the server, so a forged one for an unasked question is refused.
 */
class NewContractAssistant extends Page
{
    public const START_GUIDED = 'guided';

    public const START_COPY = 'copy';

    public const START_BLANK = 'blank';

    protected static ?string $slug = 'contracts/new';

    protected static ?string $title = 'New contract';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $start = self::START_GUIDED;

    /** @var array<string, mixed> */
    #[Locked]
    public array $answers = [];

    public string $client = '';

    public string $ownName = '';

    /** @var list<string> */
    public array $ticks = [];

    public bool $pendingOther = false;

    public string $blankName = '';

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'new-contract';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::CREATE_PERMISSION);
    }

    /**
     * The top bar's breadcrumb: the last item is this page, unlinked.
     *
     * @return list<array{label: string, url: string|null}>
     */
    public static function crumbs(?string $ignored = null): array
    {
        return [['label' => 'Contracts', 'url' => ContractList::getUrl()], ['label' => 'New contract', 'url' => null]];
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Full;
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
        return $schema->components([View::make('filament.staff.contract-builder.new-contract')->viewData(fn (): array => $this->viewData())]);
    }

    /** @return array<string, mixed> */
    private function viewData(): array
    {
        $next = GuidedTree::next($this->answers);
        $done = [];

        foreach (GuidedTree::order($this->answers) as $key) {
            if (! array_key_exists($key, $this->answers)) {
                break;
            }

            $done[] = ['key' => $key, 'text' => GuidedTree::question($key, $this->answers)['text'], 'answer' => GuidedTree::label($key, $this->answers), 'ack' => GuidedTree::ack($key, $this->answers)];
        }

        return [
            'backUrl' => ContractList::getUrl(),
            'start' => $this->start,
            'pendingOther' => $this->pendingOther,
            'ticks' => $this->ticks,
            'done' => $done,
            'ask' => $next === null ? null : GuidedTree::question($next, $this->answers),
            'finished' => $next === null,
            'count' => count(GuidedTree::order($this->answers)),
            'summary' => GuidedTree::summary($this->answers),
            'canBuild' => self::permits(ContractParts::UPDATE_PERMISSION),
        ];
    }

    private static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    private function guard(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    public function chooseStart(string $start): void
    {
        $this->guard();
        // Copy another contract has no service yet: it is shown disabled, and refused here.
        abort_unless(in_array($start, [self::START_GUIDED, self::START_BLANK], true), 422);
        $this->start = $start;
        $this->resetErrorBag();
    }

    /** Question 1 (the client's name) and every one-choice question. */
    public function answer(string $key, mixed $value = null): void
    {
        $this->guard();
        $this->resetErrorBag();

        try {
            $own = $key === 'diff' && $value === 'other' ? $this->ownName : null;
            $this->answers = GuidedTree::accept($this->answers, $key, $key === 'name' ? $this->client : $value, $own);
        } catch (ValidationException $invalid) {
            $this->setErrorBag($invalid->validator->errors());

            return;
        }

        $this->pendingOther = false;
        $this->ticks = [];
    }

    /** Opens the "what is it called?" box for "Differs by something else". */
    public function askOwnName(): void
    {
        $this->guard();
        abort_unless(GuidedTree::next($this->answers) === 'diff', 422);
        $this->pendingOther = true;
    }

    public function toggleTick(string $choice): void
    {
        $this->guard();
        $this->ticks = in_array($choice, $this->ticks, true) ? array_values(array_diff($this->ticks, [$choice])) : [...$this->ticks, $choice];
    }

    public function confirmTicks(): void
    {
        $this->answer((string) GuidedTree::next($this->answers), $this->ticks);
    }

    /** Change: takes this answer and every later one away, and asks it again. */
    public function change(string $key): void
    {
        $this->guard();
        abort_unless(array_key_exists($key, $this->answers), 422);
        $this->answers = GuidedTree::clearFrom($this->answers, $key);
        $this->client = (string) ($this->answers['name'] ?? $this->client);
        $this->pendingOther = false;
        $this->ticks = [];
        $this->resetErrorBag();
    }

    public function create(): void
    {
        $this->guard();
        $this->resetErrorBag();
        $contract = null;
        $by = Auth::guard(StaffRoles::GUARD)->user();
        abort_unless($by instanceof Staff, 403);

        $made = Outcome::run(function () use (&$contract, $by): void {
            $contract = app(GuidedContract::class)->build($this->answers, $by);
        }, 'Contract created');

        $made && $contract !== null && $this->redirect(ContractBlueprint::urlFor((string) $contract->slug));
    }

    public function createBlank(): void
    {
        $this->guard();
        $this->resetErrorBag();
        $name = NewContract::cleanName($this->blankName);

        if ($name === '' || mb_strlen($name) > GuidedTree::MAX_NAME) {
            $this->addError('blankName', 'Enter a contract name of up to '.GuidedTree::MAX_NAME.' characters.');

            return;
        }

        $by = Auth::guard(StaffRoles::GUARD)->user();
        abort_unless($by instanceof Staff, 403);
        $contract = null;
        $made = Outcome::run(function () use (&$contract, $name, $by): void {
            $contract = app(NewContract::class)->create($name, $by);
        }, 'Contract created');

        $made && $contract !== null && $this->redirect(ContractBlueprint::urlFor((string) $contract->slug));
    }
}
