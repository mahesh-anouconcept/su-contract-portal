<?php

use App\Allowances\Allowances;
use App\Allowances\Balance;
use App\Allowances\OrderLines;
use App\Auth\ClientPermissions as P;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\Auth\TermsAcceptance;
use App\ContractEngine\Blocks\ContractProductOptions;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractVersions;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\Payer;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\CustomerGroup;
use App\Lunar\Models\Order;
use App\Lunar\Models\Price;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Models\Account;
use App\Models\AllowanceAccount;
use App\Models\AllowanceGroup;
use App\Models\AllowanceGroupProduct;
use App\Models\AllowanceRule;
use App\Models\AllowanceSettings;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\Role;
use App\Models\User;
use App\Orders\Checkout;
use App\Orders\OrderSubmission;
use App\Orders\PlannedLine;
use App\Support\ContractContext;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;
use Lunar\FieldTypes\Text;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Channel;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\TaxClass;
use Lunar\Models\TaxRate;
use Lunar\Models\TaxRateAmount;
use Lunar\Models\TaxZone;
use PragmaRX\Google2FAQRCode\Google2FA;
use Tests\Support\FakeStripe;
use Tests\Support\StubOrderLines;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->beforeEach(fn () => FakeStripe::install()) // no feature test can reach Stripe, even with real keys in .env
    ->in('Feature');

/** One-time codes follow the test clock (travel()), so a test can move on to the next code. */
class ClockedGoogle2FA extends Google2FA
{
    public function getTimestamp()
    {
        return (int) (Carbon::now()->getTimestamp() / $this->keyRegeneration);
    }
}

pest()->beforeEach(fn () => app()->bind(Google2FA::class, fn () => new ClockedGoogle2FA))->in('Feature');

/**
 * Every PHP file under the given project folders, as relative path => contents.
 *
 * @param  list<string>  $dirs
 * @return array<string, string>
 */
function projectPhpFiles(array $dirs): array
{
    $root = dirname(__DIR__);
    $files = [];

    foreach ($dirs as $dir) {
        if (! is_dir("$root/$dir")) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php' && ! str_contains($file->getPathname(), '/bootstrap/cache/')) {
                $files[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
            }
        }
    }

    return $files;
}

/**
 * An activated staff member with app MFA enrolled (unless $mfa is false), holding the given staff
 * roles. The default "Order desk" template has no permissions: panel access and nothing else.
 *
 * @param  array<string, mixed>  $attributes
 * @param  list<string>  $roles
 */
function staffMember(array $attributes = [], bool $mfa = true, array $roles = ['Order desk']): Staff
{
    $staff = Staff::factory()->make(['password' => 'correct horse battery staple']);
    $staff->forceFill([
        'activated_at' => now(),
        'admin' => false, // Lunar's factory flags 5% at random; staff:seed-roles upgrades flagged Task 3 admins
        'remember_token' => null, // remember-me is off, so no staff record holds one
        'app_authentication_secret' => $mfa ? app(Google2FA::class)->generateSecretKey(16) : null,
        ...$attributes,
    ])->save();

    if ($roles !== []) {
        app(StaffRoles::class)->seedRoles();
        app(StaffRoles::class)->assignFromConsole($staff, $roles);
    }

    return $staff;
}

/** A TOTP code for the principal's secret, $steps time steps ahead (each step is 30 seconds). */
function totp(HasAppAuthentication $principal, int $steps = 0): string
{
    $google2fa = app(Google2FA::class);

    return $google2fa->oathTotp((string) $principal->getAppAuthenticationSecret(), $google2fa->getTimestamp() + $steps);
}

/**
 * A fake credential, built at run time so the source holds no literal that looks like a key
 * (secret scanners flag those). The same prefix and tag always give the same value.
 */
function fakeKey(string $prefix, string $tag = 'x'): string
{
    return $prefix.'_'.substr(hash('sha256', $prefix.'|'.$tag), 0, 24);
}

function usePanel(string $id): void
{
    Filament::setCurrentPanel(Filament::getPanel($id));
}

/** The breach check is a network call: answer "not found in any breach" for every password. */
function fakeBreachCheck(): void
{
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
}

/**
 * Run a callback inside a contract.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function inContract(Contract $contract, Closure $callback): mixed
{
    return app(ContractContext::class)->run($contract, $callback);
}

/** An active super admin with MFA. */
function superAdmin(array $attributes = []): Staff
{
    return staffMember($attributes, roles: ['super_admin']);
}

/**
 * A role holding exactly these permissions, saved through StaffRoles by a separate super admin
 * (who also counts towards the two-super-admin floor).
 *
 * @param  list<string>  $permissions
 */
function roleWith(array $permissions, ?string $name = null): Role
{
    $guard = Auth::guard('staff');
    $previous = $guard->user();
    $admin = signedIn(superAdmin());

    try {
        return app(StaffRoles::class)->saveRole(null, $name ?? 'Role '.Str::random(8), null, $permissions, $admin);
    } finally {
        $previous === null ? $guard->forgetUser() : $guard->setUser($previous);
    }
}

/**
 * Runs $callback with $by signed in on the staff guard only (the person signed in before, if any,
 * comes back afterwards). For actions called directly in flows that are otherwise guest pages.
 *
 * @template T
 *
 * @param  Closure(): T  $callback
 * @return T
 */
function asStaff(Staff $by, Closure $callback): mixed
{
    $guard = Auth::guard('staff');
    $previous = $guard->user();
    $guard->setUser($by);

    try {
        return $callback();
    } finally {
        $previous === null ? $guard->forgetUser() : $guard->setUser($previous);
    }
}

/** Signs the staff member in on the staff guard (the role actions act as the signed-in person) and returns them. */
function signedIn(Staff $staff): Staff
{
    test()->actingAs($staff, 'staff');

    return $staff;
}

/** Staff holding one role with exactly these permissions. */
function staffWith(array $permissions, array $attributes = []): Staff
{
    $role = roleWith($permissions);
    $staff = staffMember($attributes, roles: [$role->name]);

    return $staff;
}

/**
 * Confirms a step-up code for $by, who must be signed in on the staff guard. A code works once,
 * so a second confirmation in one test moves the clock on by $steps time steps (30 seconds each).
 */
function stepUp(Staff $by, string $action, int $target, int $steps = 0): void
{
    test()->travel($steps * 30)->seconds();
    expect(app(StepUp::class)->confirm('staff', $action, $target, totp($by)))->toBeTrue();
}

/** The role names a staff member holds, read from the database. */
function rolesOf(Staff $staff): array
{
    return Staff::query()->findOrFail($staff->id)->roles()->pluck('name')->sort()->values()->all();
}

/**
 * Contract with a main account and two branches. Roles: Branch admin (50) and User (10).
 * People: main admin, a branch admin and a user in each branch.
 *
 * The ceiling is published as version 1 (clients hold nothing without a live version). Pass
 * `published: false` for a test that publishes its own versions; the world then has none.
 *
 * @return array<string, mixed>
 */
function clientWorld(?array $ceiling = null, bool $published = true): array
{
    $contract = Contract::factory()->create();
    app(ContractContext::class)->set($contract);
    if ($published) {
        setCeiling($contract, $ceiling ?? P::all());
    }

    $main = Account::factory()->create(['name' => 'Head office']);
    $east = Account::factory()->create(['name' => 'East', 'parent_id' => $main->id]);
    $west = Account::factory()->create(['name' => 'West', 'parent_id' => $main->id]);
    $branchAdmin = ClientRole::factory()->create(['name' => 'Branch admin', 'level' => 50, 'permissions' => [
        P::ORDER_OWN, P::VIEW_PEOPLE, P::INVITE_PEOPLE, P::ASSIGN_ROLES, P::DEACTIVATE_PEOPLE, P::APPROVE_ORDERS,
    ]]);
    $user = ClientRole::factory()->create(['name' => 'User', 'level' => 10, 'permissions' => [P::ORDER_OWN]]);

    return [
        'contract' => $contract, 'main' => $main, 'east' => $east, 'west' => $west,
        'branchAdminRole' => $branchAdmin, 'userRole' => $user,
        'owner' => clientMember($main, null, mainAdmin: true),
        'eastAdmin' => clientMember($east, $branchAdmin),
        'eastUser' => clientMember($east, $user),
        'westAdmin' => clientMember($west, $branchAdmin),
        'westUser' => clientMember($west, $user),
    ];
}

/** An activated client person with MFA, in the current contract. */
function clientMember(Account $account, ?ClientRole $role, bool $mainAdmin = false): Membership
{
    $user = User::factory()->create();
    $user->forceFill(['activated_at' => now(), 'app_authentication_secret' => 'JBSWY3DPEHPK3PXP', 'terms_accepted_at' => now(), 'terms_version' => TermsAcceptance::VERSION])->save();

    $membership = new Membership;
    $membership->forceFill([
        'user_id' => $user->id, 'account_id' => $account->id,
        'client_role_id' => $role?->id, 'is_main_admin' => $mainAdmin,
    ])->save();

    return $membership->fresh();
}

function actAs(Membership $membership): Membership
{
    test()->actingAs(User::query()->findOrFail($membership->user_id), 'web');

    return $membership;
}

/**
 * Submits a table action straight to the server, the way a crafted Livewire request would, even
 * when the screen hides it from this person, and asserts the server refused to mount it (so its
 * code never ran) and sent no success message.
 */
function assertTableActionRefused(string $page, string $name, Model $record, array $data = []): void
{
    $component = Livewire::test($page)
        ->call('mountAction', $name, [], ['table' => true, 'recordKey' => (string) $record->getKey()]);

    expect($component->instance()->mountedActions)->toBe([]);

    $component->set('mountedActions.0.data', $data)->call('callMountedAction');
    expect(session('filament.notifications'))->toBeNull();
}

/** The same for a page's header action. */
function assertHeaderActionRefused(string $page, string $name, array $data = []): void
{
    $component = Livewire::test($page)->call('mountAction', $name);

    expect($component->instance()->mountedActions)->toBe([]);

    $component->set('mountedActions.0.data', $data)->call('callMountedAction');
    expect(session('filament.notifications'))->toBeNull();
}

/** A contract price for a variant, saved through the audited model in the current contract. */
function cataloguePrice(int $variant, int $group, int $currency, int $cents): Price
{
    $price = new Price(['price' => $cents]);
    $price->forceFill([
        'priceable_type' => ProductVariant::morphName(),
        'priceable_id' => $variant,
        'customer_group_id' => $group,
        'currency_id' => $currency,
    ])->save();

    return $price;
}

function catalogueSelection(ProductVariant $variant): ContractProductVariant
{
    $product = ContractProduct::query()->where('product_id', $variant->product_id)->first();
    if ($product === null) {
        $product = new ContractProduct;
        $product->product_id = $variant->product_id;
        $product->save();
    }

    $selection = new ContractProductVariant;
    $selection->forceFill(['product_id' => $product->product_id, 'product_variant_id' => $variant->id])->save();

    return $selection;
}

/**
 * A contract's parts with a Delivery block, the widest Access ceiling (every client permission, as a
 * version always carries one) and, optionally, one custom fields block in Ordering.
 *
 * @param  list<string>  $destinations
 * @param  list<array<string, mixed>>  $fields
 * @return array<string, mixed>
 */
function contractParts(array $destinations = ['branch'], array $fields = []): array
{
    $parts = [
        'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => P::all()]]],
        'delivery' => [['type' => 'delivery', 'data' => ['destinations' => $destinations]]],
    ];

    if ($fields !== []) {
        $parts['ordering'] = [['type' => 'custom_fields', 'data' => ['fields' => $fields]]];
    }

    return $parts;
}

/** A checkout field filled in by the person ordering. */
function orderField(string $key, string $type = 'text', bool $required = false, array $extra = []): array
{
    return ['key' => $key, 'label' => ucfirst(str_replace('_', ' ', $key)), 'type' => $type, 'filled_by' => 'orderer', 'shows_on' => ['order_form', 'invoice'], 'required' => $required, ...$extra];
}

/**
 * Publishes a version of the current contract as a super admin (signed in on the staff guard
 * just for the call). Starts today unless a Sydney date is given.
 *
 * @param  array<string, mixed>|null  $parts
 * @param  array<string, int>  $windows
 */
function publishVersion(?array $parts = null, array $windows = [], ?string $on = null, AllowanceMode $mode = AllowanceMode::NextReset, ?Staff $by = null): ContractVersion
{
    $by ??= superAdmin();

    return asStaff($by, fn () => app(ContractVersions::class)->publish(
        $parts ?? contractParts(), $windows, $on ?? now('Australia/Sydney')->toDateString(), $mode, $by,
    ));
}

/**
 * Publishes a version (starting today) whose Access ceiling is these permissions; null or an empty
 * list publishes no ceiling at all. The ceiling is read from the live version, so this is how a
 * test changes what a contract's clients may do.
 *
 * @param  list<string>|null  $permissions
 */
function setCeiling(Contract $contract, ?array $permissions): ContractVersion
{
    $parts = contractParts();
    unset($parts['client_access']);

    if ($permissions !== null) {
        $parts['client_access'] = [['type' => 'access_ceiling', 'data' => ['permissions' => $permissions]]];
    }

    return inContract($contract, fn () => publishVersion($parts));
}

/** An empty Lunar order in the current contract, to attach order details to. */
function lunarOrder(): Order
{
    return Order::query()->findOrFail(StubOrderLines::order(app(ContractContext::class)->id()));
}

/**
 * Sets an account's delivery address directly through the audited model, in the current contract.
 *
 * @param  array<string, mixed>  $overrides
 */
function giveAddress(Account $account, array $overrides = [], bool $subAgent = false): Account
{
    $account->forceFill([
        'is_sub_agent' => $subAgent,
        'address_recipient' => 'Store manager',
        'address_line_one' => '1 '.$account->name.' Street',
        'address_suburb' => 'Parramatta',
        'address_state' => 'NSW',
        'address_postcode' => '2150',
        ...$overrides,
    ])->save();

    return $account;
}

/**
 * Blocks that make every part of a contract complete, keyed by part name. Overrides replace a
 * whole part's blocks.
 *
 * @param  array<string, list<array<string, mixed>>>  $overrides
 * @return array<string, list<array{type: string, data: array<string, mixed>}>>
 */
function builderBlocks(array $overrides = []): array
{
    return [
        'basic_info' => [
            ['type' => 'client_details', 'data' => ['client_name' => 'Harbour Hotels']],
            ['type' => 'contract_dates', 'data' => ['starts_on' => '2027-01-01', 'ends_on' => '2028-12-31']],
        ],
        'people_accounts' => [
            ['type' => 'staff_details', 'data' => ['departments' => ['Kitchen'], 'job_titles' => [], 'employment_types' => []]],
            ['type' => 'branches', 'data' => ['label' => 'Branch']],
        ],
        'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE]]]],
        'products_prices' => [['type' => 'products', 'data' => ['price_display' => 'show']]],
        'ordering' => [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]]],
        'payments' => [['type' => 'who_pays', 'data' => ['payer_model' => 'allowance', 'card_extras_allowed' => true]]],
        'delivery' => [['type' => 'delivery', 'data' => ['destinations' => ['branch'], 'default_destination' => 'branch']]],
        'returns' => [['type' => 'returns', 'data' => ['return_days' => 30, 'reasons' => ['Wrong size']]]],
        'invoices' => [['type' => 'invoice_schedule', 'data' => ['frequency' => 'monthly', 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@example.com', 'payment_terms_days' => 14]]],
        ...$overrides,
    ];
}

/** Staff who may see, change and publish contracts. */
function builderStaff(array $extra = []): Staff
{
    return staffWith(['ViewAny:Contract', 'Update:Contract', 'Publish:Contract', 'ViewAny:ContractVersion', ...$extra]);
}

/**
 * Saves a part of the current contract as the given staff member, signed in just for the call.
 *
 * @param  array<mixed>  $blocks
 */
function saveBuilderPart(string $part, array $blocks, Staff $by, ?string $loaded = null): ContractPart
{
    return asStaff($by, fn () => app(ContractParts::class)->save(
        ContractPartName::from($part), $blocks, $by, $loaded ?? app(ContractParts::class)->token(ContractPartName::from($part)),
    ));
}

/** Fills every part of the current contract, as the given staff member. */
function completeContract(Staff $by, array $overrides = []): void
{
    foreach (builderBlocks($overrides) as $part => $blocks) {
        saveBuilderPart($part, $blocks, $by);
    }
}

/** A product in the current contract (task 6A's contract_products), returning the product id. */
function builderProduct(string $name = 'Chef jacket'): int
{
    Language::query()->firstOr(fn () => Language::factory()->create(['code' => 'en', 'default' => true]));
    $product = Product::factory()->create(['status' => 'published', 'attribute_data' => collect(['name' => new TranslatedText(collect(['en' => $name]))])]);
    $selection = new ContractProduct;
    $selection->product_id = $product->id;
    $selection->save();
    app()->forgetInstance(ContractProductOptions::class);

    return $product->id;
}

/*
 * Allowances (Task 12A).
 */

/** Uses the stub order lines (13A builds the real ones) for this test. */
function useStubOrderLines(): void
{
    StubOrderLines::$covered = [];
    StubOrderLines::$failCover = false;
    app()->bind(OrderLines::class, StubOrderLines::class);
}

/** A published Lunar product that the current contract sells. Returns the product id. */
function contractProduct(): int
{
    if (! Language::query()->where('default', true)->exists()) {
        Language::factory()->create(['code' => 'en', 'default' => true]);
    }

    $product = Product::factory()->create(['status' => 'published']);
    $selection = new ContractProduct;
    $selection->product_id = $product->id;
    $selection->save();

    return $product->id;
}

/**
 * An allowance group in the current contract, saved directly (set-up permissions are tested
 * through AllowanceRules itself), with its products and rules.
 *
 * @param  list<int>  $productIds
 * @param  list<array<string, mixed>>  $rules
 */
function allowanceGroup(string $name, array $productIds = [], array $rules = [['kind' => 'replacement', 'quantity' => 3]]): AllowanceGroup
{
    $group = new AllowanceGroup;
    $group->forceFill(['name' => $name])->save();

    foreach ($productIds as $productId) {
        $link = new AllowanceGroupProduct;
        $link->forceFill(['allowance_group_id' => $group->id, 'product_id' => $productId])->save();
    }

    foreach ($rules as $rule) {
        $model = new AllowanceRule;
        $model->forceFill(['allowance_group_id' => $group->id, ...$rule])->save();
    }

    return $group;
}

/** The current contract's allowance settings, saved directly. */
function allowanceSettings(array $attributes): AllowanceSettings
{
    $settings = AllowanceSettings::current();
    $settings->forceFill($attributes)->save();

    return $settings;
}

function allowanceAccount(Membership $person, AllowanceGroup $group): AllowanceAccount
{
    return AllowanceAccount::query()->where('membership_id', $person->id)->where('allowance_group_id', $group->id)->firstOrFail();
}

function balanceOf(Membership $person, AllowanceGroup $group): Balance
{
    $id = allowanceAccount($person, $group)->id;

    return app(Allowances::class)->balances([$id])[$id];
}

/** [available, reserved, used] for a person and group. */
function figures(Membership $person, AllowanceGroup $group): array
{
    $balance = balanceOf($person, $group);

    return [$balance->available, $balance->reserved, $balance->used];
}

/** Every allowance row and the audit count, unscoped, to prove a refused action changed nothing. */
function allowanceData(): string
{
    return json_encode([
        DB::table('allowance_entries')->orderBy('id')->get(),
        DB::table('allowance_accounts')->orderBy('id')->get(),
        DB::table('allowance_adjustment_requests')->orderBy('id')->get(),
        DB::table('allowance_rules')->orderBy('id')->get(),
        DB::table('allowance_groups')->orderBy('id')->get(),
        DB::table('allowance_settings')->orderBy('id')->get(),
        DB::table('audits')->count(),
    ]);
}

/** A client admin in the east branch (level 40) who may see their team and their allowances, and request changes. */
function allowanceAdmin(array $w): Membership
{
    $role = ClientRole::factory()->create(['name' => 'Allowance admin '.Str::random(4), 'level' => 40, 'permissions' => [P::VIEW_PEOPLE, P::VIEW_ALLOWANCES, P::REQUEST_ALLOWANCES]]);

    return clientMember($w['east'], $role);
}

/*
 * Payer split, approvals and order states (Task 12B).
 */

/** The stub order lines for allowances (12A) and the same lines as 12B reads them (13A builds the real ones). */
function useStubOrders(): void
{
    useStubOrderLines();
}

/**
 * A contract's parts with the "who pays" and approval blocks.
 *
 * @param  array<string, mixed>  $whoPays
 * @param  array<string, mixed>  $approvals
 * @return array<string, mixed>
 */
function orderParts(array $whoPays = ['card_extras' => true], array $approvals = ['mode' => 'su']): array
{
    return [
        ...contractParts(),
        'payments' => [['type' => 'who_pays', 'data' => $whoPays]],
        'ordering' => [['type' => 'approvals', 'data' => $approvals]],
    ];
}

/**
 * A client world with a live version, a "Tops" allowance of $allowance units and a product in it.
 * The east user has started their allowance. Returns clientWorld() plus: product, tops, version.
 *
 * @param  array<string, mixed>  $whoPays
 * @param  array<string, mixed>  $approvals
 * @return array<string, mixed>
 */
function orderWorld(array $whoPays = ['card_extras' => true], array $approvals = ['mode' => 'su'], int $allowance = 2): array
{
    useStubOrders();
    $w = clientWorld();
    $w['version'] = publishVersion(orderParts($whoPays, $approvals));
    $w['product'] = contractProduct();
    $w['tops'] = allowanceGroup('Tops', [$w['product']], [['kind' => 'replacement', 'quantity' => $allowance]]);

    foreach (['eastUser', 'westUser', 'eastAdmin', 'owner'] as $who) {
        app(Allowances::class)->start($w[$who]);
    }

    return $w;
}

/**
 * Saves an order the way 13A will: a Lunar order, its contract terms (as $buyer) and the planned
 * lines in the stub tables. Returns the order id. $buyer is left signed in.
 *
 * @param  list<PlannedLine>  $plan
 */
function placeOrder(Membership $buyer, Membership $wearer, array $plan): int
{
    actAs($buyer);
    $order = lunarOrder();
    app(ContractVersions::class)->pinOrder($order->id, []);

    foreach ($plan as $line) {
        StubOrderLines::line(app(ContractContext::class)->id(), $wearer->id, $line->productId, $line->quantity, [
            'label' => $line->label,
            'employer_funded' => $line->payer === Payer::Employer && $line->allowanceGroupId !== null,
            'paid_by_card' => $line->payer === Payer::Employee,
            'payer' => $line->payer->value,
            'allowance_group_id' => $line->allowanceGroupId,
            'unit_cents' => $line->unitCents,
            'gst_cents' => $line->gstCents(),
        ], $order->id);
    }

    return $order->id;
}

/** One planned line, by default the employer paying for 1 funded top at $11.00 with $1.00 GST. */
function plannedLine(int $productId, int $quantity = 1, Payer $payer = Payer::Employer, ?int $group = null, int $unit = 1100, int $gst = 100): PlannedLine
{
    return new PlannedLine($productId, 'Polo shirt', $quantity, $payer, $group, $unit, $gst);
}

/** Places and submits an order for $wearer, bought by $buyer, with the given lines. Returns the order id. */
function submitOrder(Membership $buyer, Membership $wearer, array $plan): int
{
    $id = placeOrder($buyer, $wearer, $plan);
    actAs($buyer);
    app(OrderSubmission::class)->submit($id, $wearer);

    return $id;
}

function orderOf(int $orderId): OrderDetail
{
    return OrderDetail::query()->where('order_id', $orderId)->firstOrFail();
}

/** An order's state, read straight from the database. */
function stateOf(int $orderId): string
{
    return (string) DB::table('order_details')->where('order_id', $orderId)->value('state');
}

/** Every order, approval, refund, log and allowance row plus the audit count, to prove a refused action changed nothing. */
function orderData(): string
{
    return json_encode([
        DB::table('order_details')->orderBy('id')->get(),
        DB::table('order_approvals')->orderBy('id')->get(),
        DB::table('refund_requests')->orderBy('id')->get(),
        DB::table('order_state_changes')->orderBy('id')->get(),
        allowanceData(),
    ]);
}

/** A client admin of the given branch who may approve orders (level 50). */
function approverIn(Account $account, int $level = 50): Membership
{
    $role = ClientRole::factory()->create(['name' => 'Approver '.Str::random(5), 'level' => $level, 'permissions' => [P::ORDER_OWN, P::APPROVE_ORDERS, P::VIEW_PEOPLE]]);

    return clientMember($account, $role);
}

/** Whether the database refuses $statement (run in its own savepoint, so the test transaction survives). */
function dbRefuses(Closure $statement): bool
{
    try {
        DB::transaction($statement);
    } catch (Throwable) {
        return true;
    }

    return false;
}

/*
 * Storefront and checkout (Task 13A).
 */

/**
 * A shop in a new contract (the current contract afterwards): clientWorld() with a live version,
 * a "Tops" product in a two-unit allowance group with two sizes at $1000.00 ex GST, a "Cap" with no
 * allowance at $500.00 ex GST, and an address on the East branch. Prices carry 10 percent GST.
 * Returns clientWorld() plus: tops (variant S), topsM, cap (variants), topsProduct, capProduct,
 * group, version. The East people have started their allowance.
 *
 * @param  array<string, mixed>  $whoPays
 * @param  array<string, mixed>  $approvals
 * @param  list<string>  $destinations
 * @param  list<array<string, mixed>>  $fields
 * @param  bool  $publish  false leaves the contract with no live version
 * @return array<string, mixed>
 */
function shopWorld(array $whoPays = ['card_extras' => true], array $approvals = ['mode' => 'none'], int $allowance = 2, array $destinations = ['branch'], array $fields = [], bool $publish = true): array
{
    if (! Language::query()->where('default', true)->exists()) {
        Language::factory()->create(['code' => 'en', 'default' => true]);
    }

    if (! Channel::query()->where('default', true)->exists()) {
        Channel::factory()->create(['default' => true]);
    }

    $aud = Currency::query()->where('code', 'AUD')->first() ?? Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2, 'default' => true]);
    $taxClass = TaxClass::query()->where('default', true)->first() ?? TaxClass::factory()->create(['default' => true]);

    if (! TaxZone::query()->where('default', true)->exists()) {
        $zone = TaxZone::factory()->create(['zone_type' => 'country', 'default' => true, 'price_display' => 'tax_exclusive']);
        TaxRateAmount::factory()->create(['tax_rate_id' => TaxRate::factory()->create(['tax_zone_id' => $zone->id, 'name' => 'GST'])->id, 'tax_class_id' => $taxClass->id, 'percentage' => 10]);
    }

    $w = clientWorld(published: $publish);
    $parts = orderParts($whoPays, $approvals);
    $parts['delivery'] = contractParts($destinations)['delivery'];

    if ($fields !== []) {
        $parts['ordering'][] = ['type' => 'custom_fields', 'data' => ['fields' => $fields]];
    }

    $w['version'] = $publish ? publishVersion($parts) : null;
    $group = CustomerGroup::query()->sole();
    $product = function (string $name, array $skus) use ($taxClass, $group, $aud): array {
        $product = Product::factory()->create(['status' => 'published', 'attribute_data' => collect(['name' => new TranslatedText(collect(['en' => new Text($name)]))])]);
        $variants = [];

        foreach ($skus as $sku => $cents) {
            $variant = ProductVariant::factory()->for($product, 'product')->create(['sku' => $sku, 'tax_class_id' => $taxClass->id, 'stock' => 100, 'purchasable' => 'in_stock']);
            catalogueSelection($variant);
            cataloguePrice($variant->id, $group->id, $aud->id, $cents);
            $variants[] = $variant;
        }

        return [$product, $variants];
    };

    [$tops, [$w['tops'], $w['topsM']]] = $product('Polo shirt', [fake()->unique()->bothify('POLO-S-####') => 1000, fake()->unique()->bothify('POLO-M-####') => 1000]);
    [$cap, [$w['cap']]] = $product('Cap', [fake()->unique()->bothify('CAP-####') => 500]);
    $w['topsProduct'] = $tops->id;
    $w['capProduct'] = $cap->id;
    $w['group'] = allowanceGroup('Tops', [$tops->id], [['kind' => 'replacement', 'quantity' => $allowance]]);
    giveAddress($w['east']);

    foreach (['eastUser', 'westUser', 'eastAdmin', 'owner'] as $who) {
        app(Allowances::class)->start($w[$who]);
    }

    return $w;
}

/** The signed-in person's cart gets $quantity of a variant, through the real cart service. */
function stockCart(Membership $member, ProductVariant $variant, int $quantity): void
{
    actAs($member);
    app(ContractCart::class)->add($variant->id, $quantity);
}

/** Everything checkout writes, plus the audit count, to prove a refused checkout changed nothing. */
function checkoutData(): string
{
    return json_encode([
        DB::table('lunar_orders')->orderBy('id')->get(),
        DB::table('lunar_order_lines')->orderBy('id')->get(),
        DB::table('lunar_order_addresses')->orderBy('id')->get(),
        DB::table('order_details')->orderBy('id')->get(),
        DB::table('order_state_changes')->orderBy('id')->get(),
        DB::table('allowance_entries')->orderBy('id')->get(),
        DB::table('lunar_carts')->orderBy('id')->get(),
        DB::table('lunar_cart_lines')->orderBy('id')->get(),
        DB::table('audits')->count(),
    ]);
}

/** Sets an order's state directly for test set-up, stepping round the database's state-move trigger. */
function forceState(int $orderId, string $state): void
{
    DB::statement('alter table order_details disable trigger order_details_state_moves');
    DB::table('order_details')->where('order_id', $orderId)->update(['state' => $state]);
    DB::statement('alter table order_details enable trigger order_details_state_moves');
}

/** Task 14: Stripe's transport is replaced for the test, so no call ever reaches Stripe. */
function fakeStripe(): FakeStripe
{
    return FakeStripe::install();
}

/**
 * A Stripe event body with a valid signature for the test webhook secret.
 *
 * @param  array<string, mixed>  $object
 * @return array{0: string, 1: array<string, string>} the raw body and its headers
 */
function signedStripeEvent(string $type, array $object, string $eventId = 'evt_test_1', ?string $secret = null, ?int $timestamp = null, bool $livemode = false): array
{
    $payload = json_encode([
        'id' => $eventId, 'object' => 'event', 'api_version' => '2025-01-01', 'created' => time(),
        'type' => $type, 'data' => ['object' => $object], 'livemode' => $livemode,
    ], JSON_THROW_ON_ERROR);
    $t = $timestamp ?? time();
    $signature = hash_hmac('sha256', "{$t}.{$payload}", $secret ?? 'whsec_fake');

    return [$payload, ['Stripe-Signature' => "t={$t},v1={$signature}", 'Content-Type' => 'application/json']];
}

/** Task 14: a contract (with its client people, as clientWorld() builds them) that has a published version, so orders can be pinned in it. */
function contractWithVersion(): Contract
{
    $world = clientWorld();
    publishVersion(orderParts());

    return $world['contract'];
}

/** Task 14: a Lunar order pinned in the contract (refund requests need a real order of their contract). Returns its id. */
/**
 * A real order line (employee-paid, $10,000.00) for refund tests, one per order and key, in the
 * current contract. Refund requests are tied to real lines by the database.
 */
function refundLine(int $orderId, int $key): int
{
    static $made = [];

    return $made["{$orderId}:{$key}"] ??= (function () use ($orderId): int {
        $contractId = app(ContractContext::class)->id();
        $member = Membership::query()->where('contract_id', $contractId)->orderBy('id')->firstOrFail();

        return StubOrderLines::line($contractId, $member->id, contractProduct(), 1, ['payer' => 'employee', 'unit_cents' => 1000000], $orderId);
    })();
}

function pinOrderIn(Contract $contract): int
{
    return inContract($contract, function () use ($contract): int {
        actAs(Membership::query()->where('contract_id', $contract->id)->orderBy('id')->firstOrFail()); // the main admin, who can order
        $order = lunarOrder();
        app(ContractVersions::class)->pinOrder($order->id, []);

        return $order->id;
    });
}

/*
 * Client order screens (Task 13B).
 */

/** Places an order through the real checkout: $buyer fills their cart and orders for $wearer, sent to the wearer's branch. */
function placeShopOrder(Membership $buyer, Membership $wearer, ProductVariant $variant, int $quantity = 1): OrderDetail
{
    stockCart($buyer, $variant, $quantity);
    actAs($buyer);

    return app(Checkout::class)->place($wearer->id, 'branch:'.$wearer->account_id, [], (string) Str::uuid());
}

/** Lets the roles in $roles order for others, see team orders and allowances and read reports. */
function grantClientPermissions(ClientRole $role, array $permissions): void
{
    $role->forceFill(['permissions' => array_values(array_unique([...$role->permissions, ...$permissions]))])->save();
}
