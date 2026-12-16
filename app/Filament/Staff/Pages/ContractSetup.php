<?php

namespace App\Filament\Staff\Pages;

use App\Auth\ClientInvitations;
use App\Auth\PanelAccess;
use App\Auth\StaffContracts;
use App\Branding\SignInBrand;
use App\ContractEngine\ContractFlowSummary;
use App\ContractEngine\ContractParts;
use App\ContractEngine\SetupOverview;
use App\Enums\ContractPartName;
use App\Filament\Outcome;
use App\Filament\Staff\Pages\Concerns\ManagesContractAccounts;
use App\Filament\Staff\Pages\Concerns\PublishesContract;
use App\Models\Account;
use App\Models\ContractPart;
use App\Models\Membership;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\IconSize;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Override;

/**
 * Guided new-contract set-up (`/admin/contracts/{slug}/setup`, Figma 14:2 and 14:468): six steps
 * (Client, People, Catalogue, Rules, Branding, Publish), each saying why it is asked. Progress is
 * counted from what exists in the contract, so a person can leave and come back. Invitations made
 * here are held and go out only when the contract is published (ClientInvitations::releaseHeld).
 *
 * Safety: the contract id is locked, the contract context is set on every request before any record
 * loads, and only a contract the person may see is found (404 otherwise). The Client step saves
 * through ContractParts, the People step through AccountTree and ClientInvitations, and Publish
 * through ContractPublisher; each checks the permission and the contract again.
 */
class ContractSetup extends Page
{
    use ManagesContractAccounts;
    use PublishesContract;

    #[Locked]
    public int $contractId = 0;

    #[Url(as: 'step')]
    public string $step = 'overview';

    /** The account whose switches the side panel shows (read inside this contract on every use). */
    public int $selected = 0;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, string> */
    #[Locked]
    public array $loaded = [];

    protected static ?string $slug = 'contracts/setup';

    protected static ?string $title = 'Set up contract';

    protected static bool $shouldRegisterNavigation = false;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/setup';
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'contract-setup';
    }

    public static function canAccess(): bool
    {
        return PanelAccess::staffCan(ContractList::VIEW_PERMISSION);
    }

    public static function canSeePeople(): bool
    {
        return PeopleDirectory::canAccess();
    }

    public static function permits(string $permission): bool
    {
        return PanelAccess::staffCan($permission);
    }

    public function mount(string $contract): void
    {
        $found = StaffContracts::findBySlug($contract);
        abort_if($found === null, 404);

        // The address opens the Client group of the contract editor; the old screen stays only until C10 removes it.
        if (request()->routeIs('*pages.contract-setup')) {
            abort_unless(static::canAccess(), 403);
            throw new HttpResponseException(new RedirectResponse(ContractEditor::getUrl(['contract' => $found->slug, 'group' => 'client']), 302));
        }

        $this->contractId = $found->id;
        $this->enterContract();
        $this->step = array_key_exists($this->step, SetupOverview::STEPS) ? $this->step : 'overview';
        $this->getSchema('form')?->fill($this->clientState());
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->enterContract();
    }

    public function getTitle(): string
    {
        return 'Set up '.$this->contract()->name;
    }

    /**
     * The breadcrumb (Figma 14:2): Contracts, then this contract's name.
     *
     * @return array{label: string, url: string, current: string}|null
     */
    public static function trail(?string $contract): ?array
    {
        $found = $contract === null ? null : StaffContracts::findBySlug($contract);

        return $found === null ? null : ['label' => 'Contracts', 'url' => ContractList::getUrl(), 'current' => $found->name];
    }

    public function getBreadcrumbs(): array
    {
        return [ContractList::getUrl() => 'Contracts', $this->contract()->name];
    }

    /** Figma 14:2: tile, "Set up {name}", status pill, the reassurance line, and the two actions. */
    public function getHeader(): ?ViewContract
    {
        $contract = $this->contract();

        return view('filament.staff.setup.header', [
            'contract' => $contract,
            'initials' => collect(preg_split('/\s+/', trim($contract->name)) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode(''),
            'tile' => $contract->brand_primary ?? '#5b3cc4',
            'actions' => $this->getCachedHeaderActions(),
            'saved' => $this->savedAgo(),
        ]);
    }

    /** When anything in this contract was last saved, as "2 min ago" (Figma 14:2 and 14:1024). */
    private function savedAgo(): string
    {
        $last = ContractPart::query()->max('updated_at');
        $at = $last === null ? $this->contract()->updated_at : max($this->contract()->updated_at, Carbon::parse($last));

        return $at->diffForHumans();
    }

    /** @return list<Action> */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('previewPortal')
                ->label('Preview portal')->icon('heroicon-m-eye')->iconSize(IconSize::Small)->color('gray')
                ->visible(fn (): bool => SignInBrand::signInUrl($this->openContract()) !== null)
                ->url(fn (): ?string => SignInBrand::signInUrl($this->openContract()))->openUrlInNewTab(),
            $this->publishAction()->label('Review and publish')->icon('heroicon-m-paper-airplane')->iconSize(IconSize::Small),
        ];
    }

    public function setStep(string $step): void
    {
        $this->step = array_key_exists($step, SetupOverview::STEPS) ? $step : 'overview';
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        $overview = fn (): array => app(SetupOverview::class)->read();
        $step = array_key_exists($this->step, SetupOverview::STEPS) ? $this->step : 'overview';

        return $schema->components([
            View::make('filament.staff.setup.stepper')->viewData(fn (): array => ['steps' => $overview()['steps'], 'active' => $step, 'slug' => $this->contract()->slug]),
            match ($step) {
                'overview' => View::make('filament.staff.setup.overview')->viewData(fn (): array => $this->overviewView($overview())),
                'client' => Section::make('Client and dates')
                    ->description('Why we ask: the client’s name appears on every invoice, email and sign-in page, and the dates say when people may order.')
                    ->schema([EmbeddedSchema::make('form')]),
                'people' => View::make('filament.staff.hub.accounts')->viewData(fn (): array => $this->accountsView() + ['held' => $overview()['held']]),
                default => View::make('filament.staff.setup.'.($step === 'publish' ? 'publish' : 'link'))->viewData(fn (): array => $this->stepView($step, $overview())),
            },
            View::make('filament.staff.setup.footer')->viewData(fn (): array => $this->footerView($step)),
            View::make('filament.staff.choose-contract-modals'),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            TextInput::make('client_name')->label('Client name')->required()->maxLength(120)->helperText('The company’s trading name, as its people know it.'),
            DatePicker::make('ends_on')->label('Ends on')->native(false)->displayFormat('d/m/Y')->helperText('The last day people can order. Leave empty if the contract continues with no end date. It takes effect when you publish.'),
        ])->disabled(fn (): bool => ! self::permits(ContractParts::UPDATE_PERMISSION));
    }

    /** Saves the Client step through ContractParts, which checks the permission, the contract and every field again. */
    public function saveClient(): void
    {
        abort_unless(self::permits(ContractParts::UPDATE_PERMISSION), 403);
        $this->enterContract();
        $state = $this->getSchema('form')?->getState() ?? [];
        $parts = app(ContractParts::class);
        $blocks = $this->basicInfoBlocks();
        $set = function (string $type, array $values) use (&$blocks): void {
            foreach ($blocks as $index => $block) {
                if ($block['type'] === $type) {
                    $blocks[$index]['data'] = [...$block['data'], ...$values];

                    return;
                }
            }

            $blocks[] = ['type' => $type, 'key' => null, 'data' => $values];
        };
        $set('client_details', ['client_name' => trim((string) preg_replace('/\p{Cc}/u', '', (string) $state['client_name']))]);
        $set('contract_dates', ['ends_on' => $state['ends_on'] ?: null]);

        Outcome::run(fn () => app(ContractParts::class)->save(ContractPartName::BasicInfo, $blocks, $this->staff(), $parts->token(ContractPartName::BasicInfo)), 'Client saved');
        $this->getSchema('form')?->fill($this->clientState());
    }

    /** Cancels one person's held invitation. The engine checks the permission and that it is this contract's. */
    public function cancelHeldInvitation(int $membershipId): void
    {
        $this->enterContract();
        Outcome::run(fn () => app(ClientInvitations::class)->cancelHeld($this->openContract(), $membershipId, $this->staff()), 'Held invitation cancelled');
    }

    /** @return list<array{type: string, key: string, data: array<string, mixed>}> */
    private function basicInfoBlocks(): array
    {
        $part = ContractPart::query()->where('part', ContractPartName::BasicInfo->value)->first();

        return $part === null ? [] : $part->blocks;
    }

    /** @return array<string, mixed> */
    private function clientState(): array
    {
        $data = array_column($this->basicInfoBlocks(), 'data', 'type');

        return [
            'client_name' => $data['client_details']['client_name'] ?? $this->contract()->client_name,
            'ends_on' => $data['contract_dates']['ends_on'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $overview
     * @return array<string, mixed>
     */
    private function overviewView(array $overview): array
    {
        $contract = $this->contract();
        $parts = ContractPart::query()->get()->mapWithKeys(fn (ContractPart $part): array => [$part->part->value => $part->blocks])->all();
        $people = Membership::query()->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')->count();
        $accounts = Account::query()->count();

        return [
            'overview' => $overview,
            'slug' => $contract->slug,
            'summary' => ContractFlowSummary::lines($parts, $contract->client_name),
            'headline' => number_format($people).' '.($people === 1 ? 'person' : 'people').' across '.number_format($accounts).' '.($accounts === 1 ? 'account' : 'accounts'),
            'client' => $contract->client_name ?? $contract->name,
        ];
    }

    /**
     * @param  array<string, mixed>  $overview
     * @return array<string, mixed>
     */
    private function stepView(string $step, array $overview): array
    {
        $slug = $this->contract()->slug;
        $copy = [
            'catalogue' => ['Catalogue and prices', 'Southern Uniforms decides which products this client can order and at what price. Staff only see what you add here.', 'Open the price grid', ContractCatalogue::canAccess() ? ContractCatalogue::getUrl(['contract' => $slug]) : null],
            'rules' => ['Contract rules', 'The rules say who pays, who approves, where orders go and how the client is invoiced. Each part must be complete before you can publish.', 'Open the builder', ContractBuilder::canAccess() ? ContractBuilder::getUrl(['contract' => $slug]) : null],
            'branding' => ['Branding and emails', 'The logo, colours and help contact make the portal feel like the client’s own. People see them on the sign-in page and in the shop.', 'Open branding', ContractBrandPage::canAccess() ? ContractBrandPage::getUrl(['contract' => $slug]) : null],
        ];
        [$title, $why, $label, $url] = $copy[$step] ?? ['Publish', '', '', null];

        return [
            'title' => $title, 'why' => $why, 'label' => $label, 'url' => $url,
            'overview' => $overview,
            'builderUrl' => ContractBuilder::canAccess() ? ContractBuilder::getUrl(['contract' => $slug]) : null,
            'slug' => $slug,
            'holds' => app(ClientInvitations::class)->holdsInvitations(),
            'stepUrls' => collect(SetupOverview::STEPS)->mapWithKeys(fn (string $label, string $key): array => [$key => static::getUrl(['contract' => $slug, 'step' => $key])])->all(),
            'canPublish' => $overview['problems'] === [],
        ];
    }

    /** @return array<string, mixed> */
    private function footerView(string $step): array
    {
        $keys = array_keys(SetupOverview::STEPS);
        $at = array_search($step, $keys, true);
        $slug = $this->contract()->slug;
        $url = fn (?string $key): ?string => $key === null ? null : static::getUrl(['contract' => $slug, 'step' => $key]);

        return [
            'back' => $step === 'overview' ? ContractList::getUrl() : ($at === 0 || $at === false ? $url(null) ?? static::getUrl(['contract' => $slug]) : $url($keys[$at - 1])),
            'next' => $step === 'publish' ? null : ($at === false ? $url($keys[0]) : $url($keys[$at + 1])),
            'nextLabel' => $step === 'overview' ? 'Start with the client' : ($at !== false && isset($keys[$at + 1]) ? 'Save and continue to '.SetupOverview::STEPS[$keys[$at + 1]] : null),
            'saved' => $this->savedAgo(),
            'saveClient' => $step === 'client' && self::permits(ContractParts::UPDATE_PERMISSION),
        ];
    }

    protected function partFixUrl(string $part): string
    {
        return ContractBuilder::getUrl(['contract' => $this->contract()->slug, 'tab' => $part]);
    }

    protected function afterPublished(): void
    {
        $this->redirect(ContractHub::getUrl(['contract' => $this->contract()->slug]));
    }
}
