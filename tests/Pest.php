<?php

use App\Allowances\Allowances;
use App\Allowances\Balance;
use App\Allowances\OrderLines;
use App\Auth\ClientPermissions as P;
use App\Auth\StaffRoles;
use App\Auth\StepUp;
use App\ContractEngine\Blocks\ContractProductOptions;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractVersions;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\ContractProductVariant;
use App\Lunar\Models\Price;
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
use App\Models\Role;
use App\Models\User;
use App\Support\ContractContext;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;
use Lunar\FieldTypes\TranslatedText;
use Lunar\Models\Currency;
use Lunar\Models\Language;
use Lunar\Models\Order;
use Lunar\Models\Product;
use Lunar\Models\ProductVariant;
use PragmaRX\Google2FAQRCode\Google2FA;
use Tests\Support\StubOrderLines;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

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
 * so a second confirmation in one test uses the next time step ($steps).
 */
function stepUp(Staff $by, string $action, int $target, int $steps = 0): void
{
    expect(app(StepUp::class)->confirm('staff', $action, $target, totp($by, $steps)))->toBeTrue();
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
    $user->forceFill(['activated_at' => now(), 'app_authentication_secret' => 'JBSWY3DPEHPK3PXP'])->save();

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

/** A Lunar order to attach order details to (13A gives orders their contract). */
function lunarOrder(): Order
{
    $currency = Currency::query()->where('code', 'AUD')->first()
        ?? Currency::factory()->create(['code' => 'AUD', 'decimal_places' => 2]);

    return Order::factory()->create(['currency_code' => $currency->code, 'compare_currency_code' => $currency->code]);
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
    StubOrderLines::createTables();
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
