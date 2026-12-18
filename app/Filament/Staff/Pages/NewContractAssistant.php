<?php

namespace App\Filament\Staff\Pages;

use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Auth\StaffRoles;
use App\ContractEngine\Components\GoLiveChecklist;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\Guided\GuidedContract;
use App\ContractEngine\Guided\GuidedTree;
use App\ContractEngine\NewContract;
use App\ContractEngine\Starts\ContractTemplates;
use App\ContractEngine\Starts\StartingPoints;
use App\ContractEngine\TimeWindows;
use App\Enums\AllowanceMode;
use App\Enums\ContractStatus;
use App\Filament\Outcome;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Models\ContractTemplate;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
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

    public const START_TEMPLATE = 'template';

    protected static ?string $slug = 'contracts/new';

    protected static ?string $title = 'New contract';

    protected static bool $shouldRegisterNavigation = false;

    #[Locked]
    public string $start = self::START_GUIDED;

    /** @var array<string, mixed> */
    #[Locked]
    public array $answers = [];

    public string $client = '';

    /** @var list<string> */
    public array $ticks = [];

    public string $blankName = '';

    public string $limitMoney = '';

    public string $limitItems = '';

    public string $contactName = '';

    public string $contactEmail = '';

    public string $search = '';

    /** Copy another contract and Start from a template: the contract or template picked (checked on the server when picked and again when made). */
    #[Locked]
    public int $sourceId = 0;

    /** The new client's name, for a copy or a template. */
    public string $copyName = '';

    /** Searches the contracts or templates a copy or template start offers. */
    public string $find = '';

    /** True once the pick and the name are in: the next question is the main contact. */
    #[Locked]
    public bool $contactStep = false;

    /** The readable key of the contract Create made. Set once; after it the answers can't change and the end screen offers Go live. */
    #[Locked]
    public ?string $createdSlug = null;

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
        $next = GuidedTree::next($this->answers, true);
        $done = [];

        foreach (GuidedTree::order($this->answers, true) as $key) {
            if (! array_key_exists($key, $this->answers)) {
                break;
            }

            $done[] = ['key' => $key, 'text' => GuidedTree::question($key, $this->answers)['text'], 'answer' => GuidedTree::label($key, $this->answers), 'ack' => GuidedTree::ack($key, $this->answers)];
        }

        $products = $next === 'products' && self::permits('Update:ContractProduct');

        return [
            'backUrl' => ContractList::getUrl(),
            'start' => $this->start,
            'ticks' => $this->ticks,
            'done' => $done,
            'ask' => $next === null ? null : GuidedTree::question($next, $this->answers),
            'finished' => $next === null,
            'count' => count(GuidedTree::order($this->answers, true)),
            'summary' => GuidedTree::summary($this->answers, true),
            'units' => (array) ($this->answers['unit'] ?? []),
            'canBuild' => self::permits(ContractParts::UPDATE_PERMISSION),
            'canPick' => $products,
            'results' => $products ? app(ContractCatalogueWrites::class)->productChoices(trim($this->search), [], true) : [],
            'picked' => $products && $this->ticks !== [] ? app(ContractCatalogueWrites::class)->productChoices('', array_map('intval', $this->ticks), true) : [],
            'created' => $this->createdSlug === null ? null : $this->goLiveView($this->createdSlug),
            'sources' => $this->sources(),
            'sourceId' => $this->sourceId,
            'copyName' => NewContract::cleanName($this->copyName),
            'sourceName' => $this->sourceName(),
            'contactStep' => $this->contactStep,
            'contactQuestion' => GuidedTree::question('contact', []),
        ];
    }

    /**
     * The end screen of a contract Create made: what still stops it going live (the same list the publisher and the contract page use),
     * and the day it would start. The list is read inside the contract, never assumed empty.
     *
     * @return array{url: string, items: list<array{group: string, text: string}>, starts: string, canGoLive: bool}|null
     */
    private function goLiveView(string $slug): ?array
    {
        $contract = StaffContracts::findBySlug($slug);

        if ($contract === null) {
            return null;
        }

        $items = app(ContractContext::class)->run($contract, fn (): array => $contract->status === ContractStatus::Draft ? app(GoLiveChecklist::class)->items() : [['group' => 'Contract', 'text' => 'is already live', 'where' => 'details']]);

        return [
            'url' => ContractBlueprint::tabUrl($slug, ContractBlueprint::DETAILS),
            'items' => array_map(fn (array $item): array => ['group' => $item['group'], 'text' => $item['text']], $items),
            'starts' => CarbonImmutable::now(TimeWindows::ZONE)->format('d/m/Y'),
            'canGoLive' => self::permits(ContractVersions::PUBLISH_PERMISSION),
        ];
    }

    /**
     * What Copy another contract or Start from a template offers: the contracts the person may see, or the saved templates, matching the
     * search (at most 20). Id => name.
     *
     * @return array<int, string>
     */
    private function sources(): array
    {
        if (! in_array($this->start, [self::START_COPY, self::START_TEMPLATE], true) || $this->contactStep) {
            return [];
        }

        $pattern = '%'.addcslashes(trim($this->find), '%_\\').'%';
        $query = $this->start === self::START_COPY ? StaffContracts::query() : ContractTemplate::query();

        return $query->whereLike('name', $pattern)->orderBy('name')->limit(20)->pluck('name', 'id')->map(fn (mixed $name): string => (string) $name)->all();
    }

    private function sourceName(): string
    {
        if ($this->sourceId === 0 || ! in_array($this->start, [self::START_COPY, self::START_TEMPLATE], true)) {
            return '';
        }

        return (string) ($this->start === self::START_COPY ? StaffContracts::query()->whereKey($this->sourceId)->value('name') : ContractTemplate::query()->whereKey($this->sourceId)->value('name'));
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
        abort_if($this->createdSlug !== null, 422);
        abort_unless(in_array($start, [self::START_GUIDED, self::START_COPY, self::START_TEMPLATE, self::START_BLANK], true), 422);
        $this->start = $start;
        $this->sourceId = 0;
        $this->contactStep = false;
        $this->find = '';
        $this->resetErrorBag();
    }

    /** Copy another contract and Start from a template: picks the contract or template from the list. An id the person may not see is refused. */
    public function pickSource(int $id): void
    {
        $this->guard();
        abort_if($this->createdSlug !== null || $this->contactStep, 422);
        abort_unless(in_array($this->start, [self::START_COPY, self::START_TEMPLATE], true), 422);
        $found = $this->start === self::START_COPY ? StaffContracts::query()->whereKey($id)->exists() : ContractTemplate::query()->whereKey($id)->exists();
        abort_unless($found, 404);
        $this->sourceId = $id;
        $this->resetErrorBag();
    }

    /** The pick and the new client's name are in: the next question is the main contact (the same one the questions end with). */
    public function continueToContact(): void
    {
        $this->guard();
        abort_if($this->createdSlug !== null, 422);
        $this->resetErrorBag();
        $name = NewContract::cleanName($this->copyName);

        if ($this->sourceId === 0) {
            $this->addError('sourceId', $this->start === self::START_COPY ? 'Choose a contract to copy.' : 'Choose a template.');
        }

        if ($name === '' || mb_strlen($name) > GuidedTree::MAX_NAME) {
            $this->addError('copyName', 'Enter the client’s name, up to '.GuidedTree::MAX_NAME.' characters.');
        }

        $this->getErrorBag()->isEmpty() && $this->contactStep = true;
    }

    /** Back from the main contact question to the pick. */
    public function backToPick(): void
    {
        $this->guard();
        abort_if($this->createdSlug !== null, 422);
        $this->contactStep = false;
        $this->resetErrorBag();
    }

    /** Makes the draft from the copy or the template, with the main contact, in one transaction. The server checks the pick again. */
    public function createFromStart(): void
    {
        $this->guard();
        abort_if($this->createdSlug !== null || ! $this->contactStep || ! in_array($this->start, [self::START_COPY, self::START_TEMPLATE], true), 422);
        $this->resetErrorBag();
        $by = Auth::guard(StaffRoles::GUARD)->user();
        abort_unless($by instanceof Staff, 403);

        try {
            $contact = GuidedTree::contact(['name' => $this->contactName, 'email' => $this->contactEmail]);
        } catch (ValidationException $invalid) {
            $this->setErrorBag($invalid->validator->errors());

            return;
        }

        $contract = null;
        $made = Outcome::run(function () use (&$contract, $by, $contact): void {
            $contract = $this->start === self::START_COPY
                ? app(StartingPoints::class)->copy($this->sourceId, $this->copyName, $by, $contact)
                : app(ContractTemplates::class)->start($this->sourceId, $this->copyName, $by, $contact);
        }, 'Contract created');

        $made && $contract !== null && $this->createdSlug = (string) $contract->slug;
    }

    /** Question 1 (the client's name) and every one-choice question. */
    public function answer(string $key, mixed $value = null): void
    {
        $this->guard();
        abort_if($this->createdSlug !== null, 422);
        $this->resetErrorBag();

        try {
            $this->answers = GuidedTree::accept($this->answers, $key, match ($key) {
                'name' => $this->client,
                'limit' => ['money' => $this->limitMoney, 'items' => $this->limitItems],
                'contact' => ['name' => $this->contactName, 'email' => $this->contactEmail],
                default => $value,
            }, true);
        } catch (ValidationException $invalid) {
            $this->setErrorBag($invalid->validator->errors());

            return;
        }

        $this->ticks = [];
        $this->search = '';
    }

    public function toggleTick(string $choice): void
    {
        $this->guard();
        $this->ticks = in_array($choice, $this->ticks, true) ? array_values(array_diff($this->ticks, [$choice])) : [...$this->ticks, $choice];
    }

    public function confirmTicks(): void
    {
        $this->answer((string) GuidedTree::next($this->answers, true), $this->ticks);
    }

    /** Change: takes this answer and every later one away, and asks it again. */
    public function change(string $key): void
    {
        $this->guard();
        abort_unless(array_key_exists($key, $this->answers) && $this->createdSlug === null, 422);
        $this->answers = GuidedTree::clearFrom($this->answers, $key, true);
        $this->client = (string) ($this->answers['name'] ?? $this->client);
        $this->ticks = [];
        $this->resetErrorBag();
    }

    public function create(): void
    {
        $this->guard();
        abort_if($this->createdSlug !== null, 422);
        $this->resetErrorBag();
        $contract = null;
        $by = Auth::guard(StaffRoles::GUARD)->user();
        abort_unless($by instanceof Staff, 403);

        $made = Outcome::run(function () use (&$contract, $by): void {
            $contract = app(GuidedContract::class)->build($this->answers, $by, withValues: true);
        }, 'Contract created');

        // The contract exists as a draft now. The end screen shows what still stops it going live (nothing, when every answer was given).
        $made && $contract !== null && $this->createdSlug = (string) $contract->slug;
    }

    /** Go live from the end screen: the real publish, starting today (Sydney). The publisher checks the permission and every rule again. */
    public function goLive(): void
    {
        $this->guard();
        abort_unless($this->createdSlug !== null && self::permits(ContractVersions::PUBLISH_PERMISSION), 403);
        $by = Auth::guard(StaffRoles::GUARD)->user();
        abort_unless($by instanceof Staff, 403);
        $contract = StaffContracts::findBySlug($this->createdSlug);
        abort_if($contract === null, 404);

        $published = Outcome::run(fn () => app(ContractContext::class)->run($contract, fn () => app(ContractPublisher::class)->publish(CarbonImmutable::now(TimeWindows::ZONE)->toDateString(), AllowanceMode::NextReset, $by, app(ContractParts::class)->stateToken())), 'Contract is live');

        $published && $this->redirect(ContractBlueprint::urlFor($this->createdSlug));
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
            $contract = app(NewContract::class)->create($name, $by, blank: true);
        }, 'Contract created');

        // Blank starts in Structure, where the field groups are built; staff who can't change set-up open Details instead.
        $made && $contract !== null && $this->redirect(ContractBlueprint::tabUrl((string) $contract->slug, self::permits(ContractParts::UPDATE_PERMISSION) ? ContractBlueprint::STRUCTURE : ContractBlueprint::DETAILS));
    }
}
