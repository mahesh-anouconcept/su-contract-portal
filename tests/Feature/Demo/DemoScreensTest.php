<?php

use App\Auth\TermsAcceptance;
use App\Models\ActingSession;
use App\Models\Contract;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\Role;
use App\Models\User;
use App\Support\FeatureManifests;
use Database\Seeders\DemoSeeder;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportRedirects\SupportRedirects;
use Lunar\Admin\Models\Staff;

/*
 * Every screen the feature manifests declare, opened as each demo role against the seeded demo data. The lists come
 * from the manifests and the route table, so a new page is covered with no edit here. Sign-in is the app's own guard
 * state (actingAs) for a person who has MFA enrolled, the way the other panel tests do it.
 */

const SCREENS_STAFF_PREFIX = 'filament.lunar.';
const SCREENS_CLIENT_PREFIX = 'filament.portal.';

/** Record parameters that pages read from the query string, by route name after the panel prefix. */
const SCREENS_QUERY_RECORDS = [
    'pages.returns.slip' => 'return',
];

/** Record pages whose address is inside the contract (`/contracts/{contract}/orders/{order}`): route name => address parameter => seeded record key. */
const SCREENS_PATH_RECORDS = [
    'pages.order-desk-record' => ['orderId' => 'order'],
    'pages.order-packing-slip' => ['orderId' => 'order'],
    'pages.order-packing-slip-batch' => ['batchId' => 'batch'],
    'pages.order-batch-record' => ['batchId' => 'batch'],
    'pages.invoice-record' => ['invoiceId' => 'invoice'],
    'pages.return-record' => ['returnId' => 'return'],
    'pages.person-record' => ['personId' => 'membership'],
    'pages.acting-session-record' => ['sessionId' => 'session'],
];

/**
 * Client pages each role must be refused (403 or 404), by route name after the panel prefix. The main admin is refused
 * only the recycle bin, which needs the restore grant (main admin AND can_restore), and the demo admins do not hold it.
 */
const SCREENS_EXPECTED_REFUSED = ['admin' => ['pages.recycle-bin'], 'employee' => [
    'pages.activity', 'pages.approvals', 'pages.bulk-order', 'pages.emails', 'pages.invoices', 'pages.recycle-bin',
    'pages.spend-summary', 'pages.team-allowances', 'pages.team-orders', 'resources.people.index', 'resources.roles.index',
]];

/** Pages skipped because the person has no such record: contract name => role => route names. */
const SCREENS_EXPECTED_SKIPPED = [
    'Demo Employer Pays' => ['admin' => ['pages.order-confirmation-page', 'pages.returns.slip'], 'employee' => []],
    'Demo Allowance' => ['admin' => ['pages.returns.slip'], 'employee' => ['pages.returns.slip']],
    'Demo Employee Pays' => ['admin' => ['pages.order-confirmation-page', 'pages.returns.slip'], 'employee' => []],
];

/**
 * The seeded record ids of one contract, read in its context. With a person, the order and return are the first ones
 * that person is on (a client sees only their own); a record that does not exist is 0 and its page is skipped.
 *
 * @return array<string, int>
 */
function screenRecords(Contract $contract, ?Membership $person = null): array
{
    return inContract($contract, fn (): array => [
        'contract' => $contract->id,
        'slug' => $contract->slug,
        'order' => (int) OrderDetail::query()->when($person, fn ($q) => $q->where(fn ($q) => $q->where('buyer_membership_id', $person->id)->orWhere('wearer_membership_id', $person->id)))->orderBy('order_id')->value('order_id'),
        'batch' => (int) OrderDetail::query()->whereNotNull('order_batch_id')->orderBy('order_id')->value('order_batch_id'),
        'invoice' => (int) Invoice::query()->orderBy('id')->value('id'),
        'return' => (int) OrderReturn::query()->when($person, fn ($q) => $q->whereIn('order_id', OrderDetail::query()->where(fn ($q) => $q->where('buyer_membership_id', $person->id)->orWhere('wearer_membership_id', $person->id))->select('order_id')))->orderBy('id')->value('id'),
        'membership' => (int) Membership::query()->orderBy('id')->value('id'),
        'session' => (int) ActingSession::query()->orderBy('id')->value('id'),
        'product' => (int) DB::table('contract_products')->where('contract_id', $contract->id)->orderBy('id')->value('product_id'),
    ]);
}

/** @return list<string> the declared routes of a panel (names after the prefix) */
function screenRoutes(string $panel): array
{
    $manifests = app(FeatureManifests::class);

    // The old addresses (pages.old.*, hub-old, hub-bare) and the branding page only redirect (CleanContractUrlsTest, ContractAreaRedirectTest), so the walk leaves them out.
    $redirects = ['pages.contract-hub-old', 'pages.contract-hub-bare', 'pages.contract-branding', 'pages.contract-setup'];

    return array_values(array_filter(array_unique($panel === 'staff' ? $manifests->staffRoutes() : $manifests->clientRoutes()), fn (string $name): bool => ! in_array($name, $redirects, true) && ! str_starts_with($name, 'pages.old.')));
}

/**
 * The address of a declared route, with its record parameters filled from $records.
 *
 * @param  array<string, int|string>  $records
 */
function screenUrl(string $prefix, string $name, array $records): string
{
    $route = Route::getRoutes()->getByName($prefix.$name);
    expect($route)->not->toBeNull("$prefix$name is declared but not served");

    $paths = ['contract' => $prefix === SCREENS_STAFF_PREFIX ? $records['slug'] : $records['contract'], 'orderId' => $records['order'], 'productId' => $records['product']];
    foreach (SCREENS_PATH_RECORDS[$name] ?? [] as $parameter => $key) {
        $paths[$parameter] = $records[$key];
    }
    $parameters = [];

    foreach ($route->parameterNames() as $parameter) {
        $parameters[$parameter] = $paths[$parameter] ?? ($name === 'resources.roles.edit' ? Role::query()->where('name', '!=', Role::SUPER_ADMIN)->value('id') : ($name === 'resources.catalogue-products.edit' ? DB::table('lunar_products')->orderBy('id')->value('id') : null));
        expect($parameters[$parameter])->not->toBeNull("$name has the parameter $parameter: tell this test where to find a record");
    }

    $query = [];
    if (isset(SCREENS_QUERY_RECORDS[$name])) {
        $query[SCREENS_QUERY_RECORDS[$name]] = $records[SCREENS_QUERY_RECORDS[$name]];
    }
    if ($prefix === SCREENS_STAFF_PREFIX) {
        $query['contract'] ??= $records['slug'];
    }

    return route($prefix.$name, $parameters + $query);
}

/**
 * One request. A Livewire page that aborts while it mounts (a 403 or 404) never reaches the step that puts Laravel's
 * redirector back, and a real server forgets that with the process. A test process keeps it, so put it back here.
 */
function screenGet(string $url): TestResponse
{
    SupportRedirects::$redirectorCacheStack = [];
    $redirector = new Redirector(app('url'));
    $redirector->setSession(app('session.store'));
    app()->instance('redirect', $redirector);

    return test()->get($url);
}

/** Signs the principal in on one guard and out of the other, with a fresh session. */
function screenSignIn(object $principal, string $guard): void
{
    foreach (['web', 'staff'] as $other) {
        Auth::guard($other)->forgetUser();
    }
    test()->flushSession();
    test()->actingAs($principal, $guard);
}

/**
 * Opens every declared route. A 200 is opened. A 403 or 404 is a refusal. A page whose record does not exist for this
 * person (id 0) is skipped, never counted as a refusal: a missing-record 404 says nothing about permission. Any other
 * status (500, a redirect that is not the sign-in or terms page) fails, naming the page.
 *
 * @param  list<array<string, int>>  $recordSets
 * @return array{opened: list<string>, refused: list<string>, skipped: list<string>}
 */
function screenOpenAll(string $prefix, array $routes, array $recordSets): array
{
    $opened = [];
    $refused = [];
    $skipped = [];

    foreach ($recordSets as $records) {
        foreach ($routes as $name) {
            $needs = SCREENS_QUERY_RECORDS[$name] ?? (array_values(SCREENS_PATH_RECORDS[$name] ?? [])[0] ?? null);
            $route = Route::getRoutes()->getByName($prefix.$name);
            $needsOrder = $route !== null && in_array('orderId', $route->parameterNames(), true);

            if (($needs !== null && ($records[$needs] ?? 0) === 0) || ($needsOrder && $records['order'] === 0)) {
                $skipped[] = $name;

                continue;
            }

            $url = screenUrl($prefix, $name, $records);
            $response = screenGet($url);
            $status = $response->getStatusCode();

            if ($status === 200) {
                $opened[] = $name;
                $content = (string) $response->getContent();
                expect($content)->not->toContain('Whoops')->not->toContain('Server Error')->and($response->exception)->toBeNull("$url raised an exception");
            } elseif (in_array($status, [403, 404], true)) {
                $refused[] = $name;
            } else {
                $location = (string) $response->headers->get('Location');
                test()->fail("$url answered $status $location");
            }
        }
    }

    return ['opened' => array_values(array_unique($opened)), 'refused' => array_values(array_unique($refused)), 'skipped' => array_values(array_unique($skipped))];
}

/**
 * The deliberate both-directions permission check. A page that is not listed here fails the test until a person states
 * who may open it: add its route name to the refused list of every role that must NOT open it, or leave it out
 * everywhere if all of them may.
 */
function screenAssertRefused(string $label, array $result, array $expectedRefused, array $expectedSkipped): void
{
    sort($expectedRefused);
    sort($expectedSkipped);
    $refused = $result['refused'];
    $skipped = $result['skipped'];
    sort($refused);
    sort($skipped);
    $hint = ' (if a page was added or its canAccess() changed, state in DemoScreensTest who may open it)';

    expect($refused)->toBe($expectedRefused, "$label: the refused pages differ from the stated expectation".$hint);
    expect($skipped)->toBe($expectedSkipped, "$label: the skipped pages differ from the stated expectation");
}

it('opens every declared screen for each demo role, and refuses the ones a role must not reach', function () {
    expect(Artisan::call('db:seed', ['--class' => DemoSeeder::class]))->toBe(0);

    $contracts = Contract::query()->orderBy('id')->get();
    expect($contracts)->toHaveCount(3);

    // One closed acting session per contract (R7), so its record page has something to open.
    $actor = Staff::query()->where('email', DemoSeeder::SUPER_ADMIN_EMAIL)->firstOrFail();
    foreach ($contracts as $contract) {
        inContract($contract, function () use ($contract, $actor): void {
            $person = Membership::query()->orderBy('id')->firstOrFail();
            (new ActingSession)->forceFill([
                'contract_id' => $contract->id, 'staff_id' => $actor->id, 'user_id' => $person->user_id, 'membership_id' => $person->id,
                'reason' => 'Demo session for the screen walk', 'started_at' => now()->subHour(), 'expires_at' => now()->subMinutes(30),
                'ended_at' => now()->subMinutes(45), 'end_reason' => 'staff_ended',
            ])->save();
        });
    }
    $records = $contracts->mapWithKeys(fn (Contract $contract): array => [$contract->id => screenRecords($contract)])->all();

    // Super admin on the staff panel: every declared page and resource, once per contract (pages take ?contract=).
    $admin = Staff::query()->where('email', DemoSeeder::SUPER_ADMIN_EMAIL)->firstOrFail();
    screenSignIn($admin, 'staff');
    $staffRoutes = screenRoutes('staff');
    $result = screenOpenAll(SCREENS_STAFF_PREFIX, ['pages.dashboard', ...$staffRoutes], array_values($records));
    screenAssertRefused('super admin', $result, [], ['pages.invoice-record', 'pages.order-batch-record', 'pages.order-packing-slip-batch']);
    expect($result['opened'])->toContain('pages.dashboard')->and(count($result["opened"]))->toBe(count($staffRoutes) - 1); // every page, the dashboard, less the bulk order page and its packing slip: the demo has no bulk order

    // Client people: each contract's main admin and its first employee.
    $clientRoutes = screenRoutes('client');
    $terms = app(TermsAcceptance::class);

    foreach ($contracts as $contract) {
        $people = inContract($contract, fn (): array => [
            'admin' => Membership::query()->where('is_main_admin', true)->firstOrFail(),
            'employee' => Membership::query()->where('is_main_admin', false)->orderBy('id')->firstOrFail(),
        ]);

        foreach ($people as $role => $membership) {
            $user = User::query()->findOrFail($membership->user_id);
            $label = "{$contract->name} {$role}";

            // As seeded, nobody has accepted the terms or enrolled an authenticator yet: the first page sends them to the terms.
            // Enrolling is what the person does at first sign-in, so the test does it for them (secret and terms) before the walk.
            if (! $terms->hasAccepted($user)) {
                screenSignIn($user, 'web');
                screenGet(screenUrl(SCREENS_CLIENT_PREFIX, 'pages.shop', $records[$contract->id]))->assertRedirect(route(SCREENS_CLIENT_PREFIX.'pages.terms'));
                $terms->accept($user->fresh());
            }

            if ($user->fresh()->getAppAuthenticationSecret() === null) {
                screenSignIn($user->fresh(), 'web');
                screenGet(route(SCREENS_CLIENT_PREFIX.'pages.shop'))->assertRedirect();
                $user->forceFill(['app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();
            }

            screenSignIn($user->fresh(), 'web');
            $result = screenOpenAll(SCREENS_CLIENT_PREFIX, $clientRoutes, [screenRecords($contract, $membership)]);
            screenAssertRefused($label, $result, SCREENS_EXPECTED_REFUSED[$role], SCREENS_EXPECTED_SKIPPED[$contract->name][$role] ?? []);
            expect(count($result['opened']) + count($result['refused']) + count($result['skipped']))->toBe(count($clientRoutes));

            // Contract A's people are refused the records of the other two contracts, by id.
            foreach ($contracts->where('id', '!=', $contract->id) as $other) {
                $theirs = $records[$other->id];
                screenGet(route(SCREENS_CLIENT_PREFIX.'pages.order-confirmation-page', ['orderId' => $theirs['order']]))->assertNotFound();
                screenGet(route(SCREENS_CLIENT_PREFIX.'pages.returns.slip', ['returnId' => $theirs['return']]))->assertNotFound();
            }

            // Nobody on the client panel reaches the staff panel.
            // /admin shows the staff sign-in form to anyone who is not signed in on the staff guard, never the dashboard.
            screenGet(route(SCREENS_STAFF_PREFIX.'pages.dashboard'))->assertRedirect();
            screenGet('/admin')->assertOk()->assertSee('Use your Southern Uniforms work account.');
            screenGet(route(SCREENS_STAFF_PREFIX.'resources.roles.index'))->assertRedirect();
            screenGet('/admin/contracts?contract='.$records[$contract->id]['slug'])->assertRedirect();
        }
    }

    // The super admin is not a client person: the client panel refuses them.
    screenSignIn($admin, 'staff');
    screenGet(screenUrl(SCREENS_CLIENT_PREFIX, 'pages.shop', reset($records)))->assertRedirect();
});
