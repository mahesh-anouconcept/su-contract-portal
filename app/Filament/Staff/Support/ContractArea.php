<?php

namespace App\Filament\Staff\Support;

use App\Auth\StaffContracts;
use App\Filament\Staff\Pages\AccountAddresses;
use App\Filament\Staff\Pages\AccountsPage;
use App\Filament\Staff\Pages\AllowanceSetup;
use App\Filament\Staff\Pages\ContractCatalogue;
use App\Filament\Staff\Pages\ContractEditor;
use App\Filament\Staff\Pages\ContractEmailsPage;
use App\Filament\Staff\Pages\ContractHub;
use App\Filament\Staff\Pages\ContractList;
use App\Filament\Staff\Pages\ContractVersionHistory;
use App\Filament\Staff\Pages\InvoicesPage;
use App\Filament\Staff\Pages\OrdersDesk;
use App\Filament\Staff\Pages\PeopleAddresses;
use App\Filament\Staff\Pages\PeopleAllowances;
use App\Models\Contract;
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
        'overview' => 'Overview', 'edit' => 'Edit contract', 'products' => 'Products', 'people' => 'People',
        'allowances' => 'Allowances', 'orders' => 'Orders', 'invoices' => 'Invoices', 'emails' => 'Emails', 'history' => 'History',
    ];

    /** @return list<array{key: string, label: string, url: string, current: bool}> */
    public static function tabs(Contract $contract, string $current): array
    {
        $tabs = [];

        foreach (self::LABELS as $key => $label) {
            $page = self::PAGES[$key] ?? ($key === 'orders' ? OrdersDesk::class : InvoicesPage::class);

            if (! $page::canAccess()) {
                continue;
            }

            $url = isset(self::PAGES[$key])
                ? $page::getUrl(['contract' => $contract->slug])
                : $page::getUrl().'?'.http_build_query(['tableFilters' => ['contract' => ['value' => $contract->id]]]);

            $tabs[] = ['key' => $key, 'label' => $label, 'url' => $url, 'current' => $key === $current];
        }

        return $tabs;
    }

    /** The header's data: breadcrumb, client name, status, internal label and the tabs. @return array<string, mixed> */
    public static function headerData(Contract $contract, string $current, ?string $section = null): array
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
        ];
    }

    /**
     * The contract a staff member means by an old address: `?contract=<slug>`, else the first one they may see.
     * Null when they may see none.
     */
    public static function contractForOldAddress(?string $asked): ?Contract
    {
        return $asked === null || $asked === '' ? StaffContracts::query()->orderBy('name')->orderBy('id')->first() : StaffContracts::findBySlug($asked);
    }

    /** Every old single-contract address and where it goes now. Registered once, in the staff panel. */
    public static function registerOldAddresses(): void
    {
        self::registerRedirects([
            '/accounts' => AccountsPage::class,
            '/people-addresses' => PeopleAddresses::class,
            '/delivery-addresses' => AccountAddresses::class,
            '/allowances/setup' => AllowanceSetup::class,
            '/allowances/people' => PeopleAllowances::class,
            '/contract-emails' => ContractEmailsPage::class,
            '/contract-versions' => ContractVersionHistory::class,
            '/contract-catalogue' => ContractCatalogue::class,
        ]);

        Route::get('/contract-branding', function () {
            $asked = request()->query('contract');
            $contract = self::contractForOldAddress(is_string($asked) ? $asked : null);
            abort_if($contract === null && is_string($asked) && $asked !== '', 404);

            return redirect()->to($contract === null ? ContractList::getUrl() : ContractEditor::getUrl(['contract' => $contract->slug, 'group' => 'client', 'tab' => 'branding']), 302);
        })->name('contract-area.old.contract-branding');
    }

    /**
     * The old single-contract addresses, which now only redirect (302) into the contract area. Registered in the staff panel's
     * authenticated routes, so a signed-in, MFA-checked staff member is needed first. A contract the person may not see gives 404.
     *
     * @param  array<string, class-string>  $targets  old path => the page that now holds it
     */
    public static function registerRedirects(array $targets): void
    {
        foreach ($targets as $old => $page) {
            Route::get($old, function () use ($page) {
                $asked = request()->query('contract');
                $contract = self::contractForOldAddress(is_string($asked) ? $asked : null);

                abort_if($contract === null && is_string($asked) && $asked !== '', 404);

                if ($contract === null) {
                    return redirect()->to(ContractList::getUrl(), 302);
                }

                $extra = array_filter(request()->except('contract'), fn (mixed $value): bool => $value !== null);

                return redirect()->to($page::getUrl(['contract' => $contract->slug] + $extra), 302);
            })->name('contract-area.old.'.str_replace('/', '-', trim($old, '/')));
        }
    }
}
