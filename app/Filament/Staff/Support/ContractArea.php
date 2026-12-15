<?php

namespace App\Filament\Staff\Support;

use App\Auth\StaffContracts;
use App\Filament\Staff\Pages\AccountAddresses;
use App\Filament\Staff\Pages\AccountsPage;
use App\Filament\Staff\Pages\ActingSessionRecord;
use App\Filament\Staff\Pages\AllowanceRequestsPage;
use App\Filament\Staff\Pages\AllowanceSetup;
use App\Filament\Staff\Pages\ContractBrandPage;
use App\Filament\Staff\Pages\ContractCatalogue;
use App\Filament\Staff\Pages\ContractEditor;
use App\Filament\Staff\Pages\ContractEmailsPage;
use App\Filament\Staff\Pages\ContractHub;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\ContractVersionHistory;
use App\Filament\Staff\Pages\InvoiceRecord;
use App\Filament\Staff\Pages\InvoicesPage;
use App\Filament\Staff\Pages\OrderApprovalsPage;
use App\Filament\Staff\Pages\OrderBatchRecord;
use App\Filament\Staff\Pages\OrderDeskRecord;
use App\Filament\Staff\Pages\OrderPackingSlip;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\PeopleAddresses;
use App\Filament\Staff\Pages\PeopleAllowances;
use App\Filament\Staff\Pages\PeopleDirectory;
use App\Filament\Staff\Pages\PersonRecord;
use App\Filament\Staff\Pages\ReturnRecord;
use App\Filament\Staff\Pages\ReturnsDesk;
use App\Filament\Staff\Pages\StaffContractAccessPage;
use App\Lunar\Models\ContractProduct;
use App\Models\Account;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Support\ContractContext;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

/**
 * The one contract area: every staff page for a single contract lives at /admin/contracts/{slug}/{section}
 * and shows the same header and tabs (view filament.staff.contract-area.header). Each tab is shown only when
 * the person may open that page (its own canAccess); the pages still check access and grants themselves.
 * Orders and invoices are the global desks, already filtered to the contract.
 */
final class ContractArea
{
    /** @var array<string, class-string> section => page */
    public const PAGES = [
        'overview' => ContractHub::class,
        'edit' => ContractEditor::class,
        'products' => ContractCatalogue::class,
        'people' => AccountsPage::class,
        'allowances' => AllowanceSetup::class,
        'emails' => ContractEmailsPage::class,
        'history' => ContractVersionHistory::class,
    ];

    private const LABELS = [
        'overview' => 'Overview', 'people' => 'People', 'products' => 'Catalogue and prices', 'allowances' => 'Allowances', 'orders' => 'Orders',
        'invoices' => 'Invoices', 'addresses' => 'Addresses', 'branding' => 'Branding', 'emails' => 'Emails', 'history' => 'History',
    ];

    /**
     * The contract tabs, as Figma B-18: Overview, People, Catalogue and prices, Allowances, Orders, Invoices, Addresses, Branding,
     * Emails, History. A tab shows only when the person may open its page; four carry a count. "Edit contract" is a button, not a tab.
     *
     * @return list<array{key: string, label: string, url: string, current: bool, count: int|null}>
     */
    public static function tabs(Contract $contract, string $current): array
    {
        $counts = null;
        $tabs = [];

        foreach (self::LABELS as $key => $label) {
            $page = match ($key) {
                'orders' => OrdersDesk::class,
                'invoices' => InvoicesPage::class,
                'addresses' => PeopleAddresses::class,
                'branding' => ContractBrandPage::class,
                default => self::PAGES[$key],
            };

            if (! $page::canAccess()) {
                continue;
            }

            $url = match (true) {
                $key === 'branding' => ContractEditor::getUrl(['contract' => $contract->slug, 'group' => 'client', 'tab' => 'branding']),
                isset(self::PAGES[$key]) || $key === 'addresses' => $page::getUrl(['contract' => $contract->slug]),
                default => self::filteredUrl($page, $contract),
            };
            $counts ??= self::counts($contract);

            $tabs[] = ['key' => $key, 'label' => $label, 'url' => $url, 'current' => $key === $current, 'count' => $counts[$key] ?? null];
        }

        return $tabs;
    }

    /** @return array<string, int> the number beside a tab: people, products, orders and addresses in this contract */
    private static function counts(Contract $contract): array
    {
        return app(ContractContext::class)->run($contract, fn (): array => [
            'people' => Membership::query()->where('is_recipient', false)->whereNull('left_on')->whereNull('deactivated_at')->count(),
            'products' => ContractProduct::query()->count(),
            'orders' => OrderDetail::query()->count(),
            'addresses' => Account::query()->whereNotNull('address_line_one')->count(),
        ]);
    }

    /** The address of a global desk, already filtered to the contract. */
    public static function filteredUrl(string $page, Contract $contract): string
    {
        return $page::getUrl().'?'.http_build_query(['contract' => $contract->slug]);
    }

    /**
     * The sub-tabs of a section: People (Accounts, People, Addresses, Delivery addresses, Staff access), Allowances
     * (Set-up, People, Requests) and Orders (Orders, Approvals, Returns). A sub-tab shows only when the person may open its page.
     *
     * @return list<array{label: string, url: string, current: bool}>
     */
    public static function subTabs(Contract $contract, string $section, ?string $current): array
    {
        $own = fn (string $page): string => $page::getUrl(['contract' => $contract->slug]);
        $filtered = fn (string $page): string => self::filteredUrl($page, $contract);

        $definitions = match ($section) {
            'people' => [
                ['Accounts', AccountsPage::class, $own], ['People', PeopleDirectory::class, $filtered], ['Addresses', PeopleAddresses::class, $own],
                ['Delivery addresses', AccountAddresses::class, $own], ['Staff access', StaffContractAccessPage::class, fn (string $page): string => $page::getUrl()],
            ],
            'allowances' => [['Set-up', AllowanceSetup::class, $own], ['People', PeopleAllowances::class, $own], ['Requests', AllowanceRequestsPage::class, $filtered]],
            'orders' => [['Orders', OrdersDesk::class, $filtered], ['Approvals', OrderApprovalsPage::class, $filtered], ['Returns', ReturnsDesk::class, $filtered]],
            default => [],
        };

        $tabs = [];

        foreach ($definitions as [$label, $page, $url]) {
            if ($page::canAccess()) {
                $tabs[] = ['label' => $label, 'url' => $url($page), 'current' => $page === $current];
            }
        }

        return $tabs;
    }

    /** The header's data: breadcrumb, client name, status, internal label and the tabs. @return array<string, mixed> */
    public static function headerData(Contract $contract, string $current, ?string $section = null, ?string $page = null): array
    {
        $client = $contract->client_name ?? $contract->name;

        return [
            'contract' => $contract,
            'client' => $client,
            'label' => $contract->name,
            'showLabel' => $contract->client_name !== null && $contract->client_name !== $contract->name,
            'section' => $section ?? (self::LABELS[$current] ?? ''),
            'listUrl' => ContractList::getUrl(),
            'tile' => $contract->brand_primary ?? '#242256',
            'initials' => collect(preg_split('/\s+/', trim($client)) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode(''),
            'tabs' => self::tabs($contract, $current),
            'subTabs' => self::subTabs($contract, $current, $page),
        ];
    }

    /**
     * The contract a staff member means by an old address: `?contract=<slug>`, else the first one they may see.
     * Null when they may see none.
     */
    public static function contractForOldAddress(?string $asked): ?Contract
    {
        if ($asked === null || $asked === '') {
            return StaffContracts::query()->orderBy('name')->orderBy('id')->first();
        }

        return ctype_digit($asked) ? StaffContracts::find((int) $asked) : StaffContracts::findBySlug($asked);
    }

    /** The route name of an old address, e.g. `/accounts` => `pages.old.accounts` (declared in the contracts manifest). */
    /**
     * The shared contract header (breadcrumb, client, tabs) above a record page, with the tab of its kind marked. The page
     * has set its record's contract in the context; with none set there is nothing to show.
     */
    public static function recordHeader(string $tab): string
    {
        $context = app(ContractContext::class);

        return $context->has() ? view('filament.staff.contract-area.record-header', ['area' => self::headerData($context->contract(), $tab)])->render() : '';
    }

    /** The readable key of a contract the person may see, for a link to a record in it (404 for any other). */
    public static function slugOf(int $contractId): string
    {
        return StaffContracts::slugs()[$contractId] ?? abort(404);
    }

    public static function oldRouteName(string $old): string
    {
        return 'pages.old.'.str_replace('/', '-', trim($old, '/'));
    }

    /** Old record addresses (the record in the query), each answered by its page with a 302 to the record inside its contract. */
    private const OLD_RECORD_ADDRESSES = [
        '/order-desk/order' => OrderDeskRecord::class, '/order-desk/bulk' => OrderBatchRecord::class, '/order-desk/packing-slip' => OrderPackingSlip::class,
        '/invoices/record' => InvoiceRecord::class, '/returns-desk/return' => ReturnRecord::class,
        '/people-directory/person' => PersonRecord::class, '/people-directory/acting-session' => ActingSessionRecord::class,
    ];

    /** Every old single-contract address and the page that answers it by redirecting (302) into the contract area. */
    public static function registerOldAddresses(): void
    {
        foreach (self::OLD_RECORD_ADDRESSES as $old => $page) {
            Route::get($old, $page)->name(self::oldRouteName($old));
        }

        foreach ([
            '/accounts' => AccountsPage::class, '/people-addresses' => PeopleAddresses::class, '/delivery-addresses' => AccountAddresses::class,
            '/allowances/setup' => AllowanceSetup::class, '/allowances/people' => PeopleAllowances::class, '/contract-emails' => ContractEmailsPage::class,
            '/contract-versions' => ContractVersionHistory::class, '/contract-catalogue' => ContractCatalogue::class, '/contract-branding' => ContractBrandPage::class,
        ] as $old => $page) {
            Route::get($old, $page)->name(self::oldRouteName($old));
        }
    }

    /** The contract's branding now lives in the editor's Branding tab: 302 there, only for a contract the person may open (404 otherwise). */
    public static function redirectToEditorBranding(string $slug): void
    {
        $contract = StaffContracts::findBySlug($slug);
        abort_if($contract === null, 404);

        throw new HttpResponseException(new RedirectResponse(ContractEditor::getUrl(['contract' => $contract->slug, 'group' => 'client', 'tab' => 'branding']), 302));
    }

    /** Called by a page opened at an old address: sends the person (302) to the same page in the contract area, or to the contracts list. */
    public static function redirectOldAddress(string $page): void
    {
        $asked = request()->query('contract') ?? request()->query('contractId');
        $contract = self::contractForOldAddress(is_string($asked) ? $asked : null);
        abort_if($contract === null && is_string($asked) && $asked !== '', 404);

        $extra = array_filter(request()->except(['contract', 'contractId']), fn (mixed $value): bool => $value !== null);
        $url = match (true) {
            $contract === null => ContractList::getUrl(),
            $page === ContractBrandPage::class => ContractEditor::getUrl(['contract' => $contract->slug, 'group' => 'client', 'tab' => 'branding']),
            default => $page::getUrl(['contract' => $contract->slug] + $extra),
        };

        throw new HttpResponseException(new RedirectResponse($url, 302));
    }
}
