<?php

namespace Database\Seeders;

use App\Allowances\AllowanceRules;
use App\Audit\AuditRow;
use App\Audit\StaffAudit;
use App\Auth\ClientAccess;
use App\Auth\ClientInvitations;
use App\Auth\ClientPermissions as P;
use App\Auth\Notifications\ClientInvited;
use App\Auth\StaffRoles;
use App\Auth\TermsAcceptance;
use App\Branding\ContractBranding;
use App\ContractEngine\AccountAddresses;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\DeliveryRules;
use App\ContractEngine\PersonAddresses;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Enums\WhoOrders;
use App\Invoicing\BusinessDetailsStore;
use App\Invoicing\InvoiceGenerator;
use App\Lunar\Cart\ContractCart;
use App\Lunar\GlobalCatalogueWriter;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\OrderLine;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\ReferenceData;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\ProductWrites;
use App\Lunar\Staff\StockWrites;
use App\Lunar\Staff\VariantWrites;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\PersonAddress;
use App\Models\Role;
use App\Models\ShipStationDispatch;
use App\Models\User;
use App\Orders\Checkout;
use App\Orders\OrderActor;
use App\Orders\OrderApprovals;
use App\Orders\OrderStates;
use App\Shipping\Data\ShipStationShipment;
use App\Shipping\ShipmentRecorder;
use App\Shipping\ShipStationOrders;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Channel;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;
use Lunar\Models\ProductType;
use PragmaRX\Google2FAQRCode\Google2FA;
use RuntimeException;
use Spatie\LaravelBlink\BlinkFacade as Blink;

/**
 * Demo data for hand testing: three contracts (employer pays with approval, allowance, employee
 * pays), a few people and some sample orders, built through the app's own services so contract
 * scope, validation and audit all apply. Local and testing only; safe to run again.
 *
 * Run it with `herd php artisan db:seed --class=DemoSeeder` (never migrate:fresh). One random
 * password is made per run and printed once. It is never stored in a file or a log.
 *
 * Services need an actor who holds an authenticator secret. A client person gets a temporary
 * secret for each call, which is cleared afterwards (so they enrol on first sign-in, as real
 * people do). The staff super admin cannot do this: the database keeps at least one active super
 * admin with a secret, so that secret stays and its setup key is printed once with the password.
 */
final class DemoSeeder extends Seeder
{
    public const DOMAIN = 'demo.example.test';

    public const SUPER_ADMIN_EMAIL = 'admin@'.self::DOMAIN;

    /** The people and settings of each demo contract. */
    public const CONTRACTS = [
        'employer' => [
            'name' => 'Demo Employer Pays', 'primary' => '#1F3A5F', 'accent' => '#8FB949', 'payer' => 'employer', 'cycle' => 14, 'approver' => 'client_admin',
            'admin' => ['Erin Employer', 'admin.employer'], 'employees' => [['Alex Employer', 'alex.employer'], ['Sam Employer', 'sam.employer']],
            'prices' => ['polo' => 2800, 'trousers' => 4500, 'vest' => 2200, 'cap' => 1500],
            'address' => ['Head office', '1 Harris Street', 'Pyrmont', 'NSW', '2009'],
            'branch' => ['Parramatta branch', '2 Macquarie Street', 'Parramatta', 'NSW', '2150'],
        ],
        'allowance' => [
            'name' => 'Demo Allowance', 'primary' => '#7A2E2E', 'accent' => '#E0A030', 'payer' => 'allowance', 'cycle' => 30, 'approver' => null,
            'admin' => ['Alana Allowance', 'admin.allowance'], 'employees' => [['Casey Allowance', 'casey.allowance'], ['Jordan Allowance', 'jordan.allowance']],
            'prices' => ['polo' => 2600, 'trousers' => 4300, 'cap' => 1400],
            'address' => ['Head office', '10 Collins Street', 'Melbourne', 'VIC', '3000'],
            'branch' => ['Richmond branch', '20 Swan Street', 'Richmond', 'VIC', '3121'],
        ],
        'employee' => [
            'name' => 'Demo Employee Pays', 'primary' => '#2E5E3E', 'accent' => '#2E86AB', 'payer' => 'person', 'cycle' => 30, 'approver' => null,
            'admin' => ['Eli Employee', 'admin.employee'], 'employees' => [['Riley Employee', 'riley.employee'], ['Taylor Employee', 'taylor.employee']],
            'prices' => ['polo' => 2400, 'trousers' => 4100, 'vest' => 2000, 'cap' => 1300],
            'address' => ['Head office', '5 Queen Street', 'Brisbane City', 'QLD', '4000'],
            'branch' => ['Fortitude Valley branch', '8 Brunswick Street', 'Fortitude Valley', 'QLD', '4006'],
        ],
    ];

    /** Global demo products: key => [name, option values, base SKU]. */
    private const PRODUCTS = [
        'polo' => ['Demo Polo shirt', ['S', 'M', 'L', 'XL'], 'DEMO-POLO'],
        'trousers' => ['Demo Work trousers', ['32', '34', '36'], 'DEMO-TROU'],
        'vest' => ['Demo Hi-vis vest', ['M', 'L', 'XL'], 'DEMO-VEST'],
        'cap' => ['Demo Cap', ['One size'], 'DEMO-CAP'],
    ];

    private string $password = '';

    private bool $resetPasswords = false;

    /** @var list<array{0: string, 1: string, 2: string}> role, name, email: people made in this run, for the printed list */
    private array $created = [];

    private ?string $superAdminKey = null;

    private ?Staff $staff = null;

    /** @var list<string> steps that could not be done through the app's services, for the printed report */
    private array $skipped = [];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('The demo seeder only runs in the local and testing environments. It was refused here.');
        }

        $this->password = Str::random(20);
        $this->resetPasswords = filter_var(getenv('DEMO_RESET_PASSWORDS'), FILTER_VALIDATE_BOOLEAN);

        $realNotifications = Notification::getFacadeRoot();
        $defaultGuard = Auth::getDefaultDriver();
        $now = Carbon::getTestNow();
        Notification::fake(); // no email leaves, and the invitation links can be read back

        try {
            $this->build();
        } finally {
            Carbon::setTestNow($now);
            Notification::swap($realNotifications);
            app(ContractContext::class)->clear();
            Auth::guard('web')->forgetUser();
            Auth::guard('staff')->forgetUser();
            Auth::shouldUse($defaultGuard);
        }

        $this->report();
    }

    private function build(): void
    {
        app(ReferenceData::class)->provision();
        $this->ensureChannel();
        $this->staff = $this->superAdmin();
        $this->signInStaff();

        app(BusinessDetailsStore::class)->save([
            'legal_name' => 'Southern Uniforms Pty Ltd (demo)', 'abn' => '51824753556', 'address' => '1 Example Street, Sydney NSW 2000',
            'email' => 'accounts@'.self::DOMAIN, 'phone' => '02 9000 0000', 'payment_details' => 'Demo only. BSB 000-000, account 12345678',
        ], $this->staff);

        $catalogue = $this->globalCatalogue();

        foreach (self::CONTRACTS as $key => $setup) {
            $this->contract($key, $setup, $catalogue);
        }
    }

    /** A fresh local database has no sales channel yet; Lunar's installer makes one on a real site. */
    private function ensureChannel(): void
    {
        if (Channel::getDefault() !== null) {
            return;
        }

        $channel = new Channel;
        $channel->forceFill(['name' => 'Webstore', 'handle' => 'webstore', 'default' => true, 'url' => null])->save();
        AuditRow::write($channel, 'created', null, [], $channel->fresh()?->getRawOriginal() ?? []);
        Blink::forget('lunar_default_'.Str::snake(Channel::class)); // Lunar remembered "no default channel" for this process
    }

    // ---------------------------------------------------------------- staff

    private function superAdmin(): Staff
    {
        $existing = Staff::query()->where('email', self::SUPER_ADMIN_EMAIL)->first();

        if ($existing instanceof Staff) {
            if ($this->resetPasswords) {
                $existing->forceFill(['password' => $this->password])->save();
                $this->created[] = ['Super admin (password reset; the authenticator key is unchanged)', 'Demo Super admin', self::SUPER_ADMIN_EMAIL];
            }

            return $existing;
        }

        $this->superAdminKey = app(Google2FA::class)->generateSecretKey(16);
        $staff = DB::transaction(function (): Staff {
            app(StaffRoles::class)->seedRoles();
            $staff = new Staff;
            $staff->forceFill([
                'first_name' => 'Demo', 'last_name' => 'Super admin', 'email' => self::SUPER_ADMIN_EMAIL, 'password' => $this->password,
                'activated_at' => now(), 'contracts_limited' => false, 'admin' => false, 'app_authentication_secret' => $this->superAdminKey,
            ])->save();
            StaffAudit::record($staff, 'created', null, [], ['email' => self::SUPER_ADMIN_EMAIL, 'first_name' => 'Demo', 'last_name' => 'Super admin']);
            app(StaffRoles::class)->assignFromConsole($staff, [Role::SUPER_ADMIN]);

            return $staff;
        });

        $this->created[] = ['Super admin (staff panel)', 'Demo Super admin', self::SUPER_ADMIN_EMAIL];

        return $staff;
    }

    private function signInStaff(): void
    {
        Auth::guard('staff')->setUser($this->staff);
        Auth::shouldUse('staff');
    }

    private function staff(): Staff
    {
        return $this->staff ?? throw new RuntimeException('The super admin is not set up.');
    }

    // -------------------------------------------------------- global catalogue

    /**
     * Products and sizes shared by every contract, made through the staff catalogue writers.
     *
     * @return array<string, array{product: Product, variants: array<string, ProductVariant>}>
     */
    private function globalCatalogue(): array
    {
        $this->signInStaff();

        // The app has no screen or rule yet for product options (sizes), so the writer's gate is open to this super admin for the run.
        if (! Gate::has('write-lunar-catalogue')) {
            Gate::define('write-lunar-catalogue', fn (Staff $actor): bool => $actor->is($this->staff()));
        }

        $option = ProductOption::query()->where('handle', 'demo-size')->first();

        if ($option === null) {
            $option = new ProductOption;
            $option->forceFill(['handle' => 'demo-size', 'name' => ['en' => 'Demo size'], 'label' => ['en' => 'Size'], 'shared' => true]);
            app(GlobalCatalogueWriter::class)->save($option);
        }

        $writer = app(GlobalCatalogueWriter::class);
        $type = ProductType::query()->orderBy('id')->firstOrFail();
        $catalogue = [];

        foreach (self::PRODUCTS as $key => [$name, $sizes, $sku]) {
            $product = Product::query()->get()->first(fn (Product $existing): bool => $existing->translateAttribute('name') === $name)
                ?? app(ProductWrites::class)->create(['name' => $name, 'description' => 'Demo product for hand testing.', 'status' => 'published', 'product_type_id' => $type->getKey()]);
            $variants = [];

            foreach ($sizes as $position => $size) {
                $value = ProductOptionValue::query()->where('product_option_id', $option->getKey())->get()->first(fn (ProductOptionValue $row): bool => $row->translate('name') === $size);

                if ($value === null) {
                    $value = new ProductOptionValue;
                    $value->forceFill(['product_option_id' => $option->getKey(), 'name' => ['en' => $size], 'position' => $position + 1]);
                    $writer->save($value);
                }

                $code = $sku.'-'.strtoupper(str_replace(' ', '', $size));
                $variant = ProductVariant::query()->where('sku', $code)->first();

                if ($variant === null) {
                    $variant = app(VariantWrites::class)->create($product, ['sku' => $code, 'option_value_ids' => [$value->getKey()]]);
                    app(StockWrites::class)->set($variant, 500, 'Demo stock');
                }

                $variants[$size] = $variant;
            }

            $catalogue[$key] = ['product' => $product, 'variants' => $variants];
        }

        return $catalogue;
    }

    // --------------------------------------------------------------- contracts

    /**
     * @param  array<string, mixed>  $setup
     * @param  array<string, array{product: Product, variants: array<string, ProductVariant>}>  $catalogue
     */
    private function contract(string $key, array $setup, array $catalogue): void
    {
        $this->signInStaff();
        $contract = Contract::query()->where('name', $setup['name'])->first();

        if ($contract === null) {
            $contract = new Contract(['name' => $setup['name'], 'status' => ContractStatus::Draft]);
            $contract->save();
        }

        app(ContractContext::class)->run($contract, function () use ($key, $setup, $catalogue, $contract): void {
            $this->branding($contract, $setup);
            $this->contractCatalogue($contract, $setup, $catalogue);
            $this->accounts($setup);
            $this->settings($key, $setup);
            $this->people($key, $contract, $setup, $catalogue);
        });
    }

    /** @param  array<string, mixed>  $setup */
    private function branding(Contract $contract, array $setup): void
    {
        if ($contract->brand_primary !== null) {
            return;
        }

        app(ContractBranding::class)->save($contract, [
            'brand_name' => $setup['name'], 'brand_primary' => $setup['primary'], 'brand_accent' => $setup['accent'],
            'help_name' => 'Demo help desk', 'help_email' => 'help@'.self::DOMAIN, 'help_phone' => '02 9000 0000', 'remove_logo' => false,
        ], null, $this->staff());
    }

    /**
     * @param  array<string, mixed>  $setup
     * @param  array<string, array{product: Product, variants: array<string, ProductVariant>}>  $catalogue
     */
    private function contractCatalogue(Contract $contract, array $setup, array $catalogue): void
    {
        $writes = app(ContractCatalogueWrites::class);
        $sold = array_intersect_key($catalogue, $setup['prices']);
        $writes->setProducts($contract, array_values(array_map(fn (array $row): int => (int) $row['product']->getKey(), $sold)));

        foreach ($sold as $key => $row) {
            $writes->setVariants($contract, $row['product'], array_values(array_map(fn (ProductVariant $variant): int => (int) $variant->getKey(), $row['variants'])));

            foreach ($row['variants'] as $variant) {
                if ($writes->currentPrice($contract, $variant) === null) {
                    $writes->setPrice($contract, $variant, $setup['prices'][$key], 'Demo price');
                }
            }
        }
    }

    /**
     * Head office and one branch, each with a delivery address.
     *
     * @param  array<string, mixed>  $setup
     */
    private function accounts(array $setup): void
    {
        foreach ([[$setup['address'], null], [$setup['branch'], 'Head office']] as [$address, $parent]) {
            [$name, $line, $suburb, $state, $postcode] = $address;

            if (Account::query()->where('name', $name)->exists()) {
                continue;
            }

            $account = new Account(['name' => $name, 'who_orders' => WhoOrders::Both, 'parent_id' => $parent === null ? null : Account::query()->where('name', $parent)->value('id')]);
            $account->save();
            app(AccountAddresses::class)->save($account, [
                'address_recipient' => $name, 'address_line_one' => $line, 'address_suburb' => $suburb, 'address_state' => $state,
                'address_postcode' => $postcode, 'address_phone' => '02 9000 0000', 'is_sub_agent' => false,
            ], $this->staff());
        }
    }

    // ----------------------------------------------------------------- settings

    /** @param  array<string, mixed>  $setup */
    private function settings(string $key, array $setup): void
    {
        $this->signInStaff();

        if ($key === 'allowance') {
            $this->allowance();
        }

        if (ContractVersion::query()->exists()) {
            return;
        }

        // The contract started 20 days ago, so the delivered sample order can have been placed under it.
        $this->backdated(20, function () use ($key, $setup): void {
            $parts = app(ContractParts::class);

            foreach ($this->builderBlocks($key, $setup) as $part => $list) {
                $name = ContractPartName::from($part);
                $parts->save($name, $list, $this->staff(), $parts->token($name));
            }

            app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->staff(), $parts->stateToken());
            $this->addOrderRules($setup);
        });
    }

    /**
     * Runs the callback with the clock set back, then puts the clock back as it was.
     *
     * @param  Closure(): void  $callback
     */
    private function backdated(int $days, Closure $callback): void
    {
        $before = Carbon::getTestNow();
        Carbon::setTestNow(CarbonImmutable::now()->subDays($days));

        try {
            $callback();
        } finally {
            Carbon::setTestNow($before);
        }
    }

    private function allowance(): void
    {
        $rules = app(AllowanceRules::class);
        $rules->saveSettings('anniversary', null, 12, 60, $this->staff());
        $group = AllowanceGroup::query()->where('name', 'Tops')->first();

        if ($group === null) {
            $polo = (int) ContractProduct::query()->whereIn('product_id', Product::query()->get()->filter(fn (Product $product): bool => $product->translateAttribute('name') === self::PRODUCTS['polo'][0])->pluck('id'))->value('product_id');
            $group = $rules->saveGroup(null, 'Tops', [$polo], $this->staff());
            $rules->saveRules($group, [['kind' => 'starter', 'quantity' => 4], ['kind' => 'replacement', 'quantity' => 4]], $this->staff());
        }
    }

    /**
     * Every part of the contract, as the builder writes it.
     *
     * @param  array<string, mixed>  $setup
     * @return array<string, list<array{type: string, data: array<string, mixed>}>>
     */
    private function builderBlocks(string $key, array $setup): array
    {
        $today = now('Australia/Sydney');
        $payer = (string) $setup['payer'];
        $ordering = [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]]];

        if ($payer === 'allowance') {
            $ordering[] = ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'retroactive_policy' => 'forward_only', 'cover_days' => 60]];
        }

        if ($setup['approver'] !== null) {
            $ordering[] = ['type' => 'approval', 'data' => ['approver' => $setup['approver'], 'expiry_days' => 14]];
        }

        return [
            'basic_info' => [
                ['type' => 'client_details', 'data' => ['client_name' => $setup['name'].' Pty Ltd']],
                ['type' => 'contract_dates', 'data' => ['starts_on' => $today->toDateString(), 'ends_on' => $today->addYears(2)->toDateString()]],
            ],
            'people_accounts' => [
                ['type' => 'staff_details', 'data' => ['departments' => ['Operations', 'Front of house'], 'job_titles' => [], 'employment_types' => []]],
                ['type' => 'branches', 'data' => ['label' => 'Branch']],
            ],
            'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => P::all()]]],
            'products_prices' => [['type' => 'products', 'data' => ['price_display' => 'show']]],
            'ordering' => $ordering,
            'payments' => [['type' => 'who_pays', 'data' => ['payer_model' => $payer, 'card_extras_allowed' => $payer !== 'employer']]],
            'delivery' => [['type' => 'delivery', 'data' => ['destinations' => ['person', 'branch'], 'default_destination' => 'person']]],
            'returns' => [['type' => 'returns', 'data' => ['return_days' => 30, 'reasons' => ['Wrong size', 'Faulty item']]]],
            'invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => $setup['cycle'], 'recipient_name' => 'Accounts', 'recipient_email' => 'accounts@'.$key.'.'.self::DOMAIN, 'payment_terms_days' => 14]]],
        ];
    }

    /**
     * The order engine reads who pays and who approves from blocks the builder does not write yet
     * (`who_pays.card_extras` and `employer_pays_all`, and an `approvals` block). The next version
     * carries the builder's blocks plus those fields, so orders behave as each contract says.
     *
     * @param  array<string, mixed>  $setup
     */
    private function addOrderRules(array $setup): void
    {
        $live = app(ContractVersions::class)->live() ?? throw new RuntimeException('The contract has no live version.');
        $parts = $live->snapshot['parts'];
        $payer = (string) $setup['payer'];

        foreach ($parts['payments'] as $index => $block) {
            if ($block['type'] === 'who_pays') {
                $parts['payments'][$index]['data'] += ['card_extras' => $payer !== 'employer', 'employer_pays_all' => $payer === 'employer'];
            }
        }

        $parts['ordering'][] = ['type' => 'approvals', 'data' => ['mode' => $setup['approver'] ?? 'none']];
        app(ContractVersions::class)->publish($parts, $live->snapshot['windows'], now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->staff());
    }

    // ------------------------------------------------------------------ people

    /**
     * @param  array<string, mixed>  $setup
     * @param  array<string, array{product: Product, variants: array<string, ProductVariant>}>  $catalogue
     */
    private function people(string $key, Contract $contract, array $setup, array $catalogue): void
    {
        $head = (int) Account::query()->where('name', $setup['address'][0])->value('id');
        $branch = (int) Account::query()->where('name', $setup['branch'][0])->value('id');
        [$adminName, $adminLocal] = $setup['admin'];
        $adminEmail = $adminLocal.'@'.self::DOMAIN;
        $admin = $this->membershipOf($adminEmail);

        if ($admin === null) {
            $this->signInStaff();
            $admin = app(ClientInvitations::class)->inviteMainAdmin($contract, $adminName, $adminEmail, $head, $this->staff());
            $this->accept($admin, 'Contract admin ('.$contract->name.')');
        } elseif ($this->resetPasswords) {
            $this->resetPassword($admin, 'Contract admin ('.$contract->name.')');
        }

        $role = ClientRole::query()->where('name', 'Employee')->first();

        if ($role === null) {
            $role = $this->asClient($admin, fn (): ClientRole => app(ClientAccess::class)->saveRole(null, 'Employee', 10, [P::ORDER_OWN], $admin));
        }

        $members = [];

        foreach ($setup['employees'] as [$name, $local]) {
            $email = $local.'@'.self::DOMAIN;
            $member = $this->membershipOf($email);

            if ($member === null) {
                $member = $this->asClient($admin, fn (): Membership => app(ClientInvitations::class)->inviteNew($name, $email, $branch, $role->getKey(), $admin));
                $this->accept($member, 'Employee ('.$contract->name.')');
            } else {
                $this->resetPassword($member, 'Employee ('.$contract->name.')');
            }

            $members[$local] = $member;
        }

        $this->addresses($setup, $members);
        if ($this->ordersMissing($key)) {
            $this->withAuthenticator($admin, fn () => $this->orders($key, $admin, array_values($members), $catalogue));
        }
    }

    /** Are any of this contract's sample orders still to place? (A run that has nothing to do leaves no trace.) */
    private function ordersMissing(string $key): bool
    {
        $labels = ['employer' => ['employer-1', 'employer-2', 'employer-3'], 'allowance' => ['allowance-1']][$key] ?? [];
        $keys = array_map(fn (string $label): string => $this->checkoutKey($label), $labels);

        return OrderDetail::query()->whereIn('checkout_key', $keys)->count() < count($keys);
    }

    private function membershipOf(string $email): ?Membership
    {
        $user = User::query()->where('email', $email)->first();

        return $user === null ? null : Membership::query()->where('user_id', $user->getKey())->first();
    }

    /** Takes the invitation the services built (nothing is emailed) and accepts it with this run's password. */
    private function accept(Membership $person, string $role): void
    {
        $user = User::query()->findOrFail($person->user_id);
        $sent = Notification::sent($user, ClientInvited::class)->last();
        $url = $sent instanceof ClientInvited ? $sent->url : throw new RuntimeException("No invitation was made for {$user->email}.");

        if (preg_match('/([0-9a-f]{80})/', $url, $match) !== 1 || ! app(ClientInvitations::class)->accept($match[1], $this->password)) {
            throw new RuntimeException("The invitation for {$user->email} could not be accepted.");
        }

        $this->created[] = [$role, (string) $user->name, (string) $user->email];
    }

    private function resetPassword(Membership $person, string $role): bool
    {
        if (! $this->resetPasswords) {
            return false;
        }

        $user = User::query()->findOrFail($person->user_id);
        $user->forceFill(['password' => $this->password])->save();
        $this->created[] = [$role.' (password reset)', (string) $user->name, (string) $user->email];

        return true;
    }

    /**
     * One delivery address per person, added by staff.
     *
     * @param  array<string, mixed>  $setup
     * @param  array<string, Membership>  $members
     */
    private function addresses(array $setup, array $members): void
    {
        $this->signInStaff();

        foreach (array_values($members) as $index => $member) {
            if (PersonAddress::query()->where('membership_id', $member->getKey())->exists()) {
                continue;
            }

            [, $line, $suburb, $state, $postcode] = $index === 0 ? $setup['address'] : $setup['branch'];
            app(PersonAddresses::class)->save($member, null, [
                'label' => 'Home', 'recipient' => User::query()->findOrFail($member->user_id)->name, 'line_one' => (string) (10 + $index).' '.preg_replace('/^\d+\s+/', '', $line),
                'suburb' => $suburb, 'state' => $state, 'postcode' => $postcode, 'phone' => '0400 000 000', 'is_default' => true,
            ], $this->staff());
        }
    }

    // --------------------------------------------------------------- sign-in

    /**
     * Runs the callback as this client person, with a temporary authenticator secret if they have
     * none. The secret is cleared again, so they set up their own on first sign-in.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function asClient(Membership $person, Closure $callback): mixed
    {
        return $this->withAuthenticator($person, function () use ($person, $callback): mixed {
            Auth::guard('web')->setUser(User::query()->findOrFail($person->user_id));
            Auth::shouldUse('web');

            try {
                return $callback();
            } finally {
                Auth::guard('web')->forgetUser();
                $this->signInStaff();
            }
        });
    }

    /**
     * Gives the person a temporary authenticator secret while the callback runs, if they have none.
     * Orders that wait for a client admin only reach one who has sign-in set up, so the admin needs
     * the secret while those orders are placed, not only while they act.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withAuthenticator(Membership $person, Closure $callback): mixed
    {
        $user = User::query()->findOrFail($person->user_id);
        $temporary = blank($user->getAppAuthenticationSecret());

        if ($temporary) {
            $user->forceFill(['app_authentication_secret' => app(Google2FA::class)->generateSecretKey(16)])->save();
        }

        try {
            return $callback();
        } finally {
            if ($temporary) {
                User::query()->findOrFail($person->user_id)->forceFill(['app_authentication_secret' => null])->save();
            }
        }
    }

    // ------------------------------------------------------------------ orders

    /**
     * @param  list<Membership>  $employees
     * @param  array<string, array{product: Product, variants: array<string, ProductVariant>}>  $catalogue
     */
    private function orders(string $key, Membership $admin, array $employees, array $catalogue): void
    {
        $v = fn (string $product, string $size): ProductVariant => $catalogue[$product]['variants'][$size];

        if ($key === 'employer') {
            [$alex, $sam] = $employees;
            $this->order($key.'-1', $alex, [[$v('polo', 'M'), 2]]); // waits for the client admin
            $second = $this->order($key.'-2', $sam, [[$v('trousers', '34'), 1], [$v('cap', 'One size'), 1]]);
            $this->approve($second, $admin);
            $this->delivered($key.'-3', $alex, $admin, [[$v('vest', 'L'), 2]]);
        }

        if ($key === 'allowance') {
            $this->order($key.'-1', $employees[0], [[$v('polo', 'L'), 2]]); // both units come from the allowance
        }
    }

    /**
     * Places an order through the real cart and checkout, as the person it is for. Returns the order id.
     *
     * @param  list<array{0: ProductVariant, 1: int}>  $items
     */
    private function order(string $label, Membership $person, array $items): int
    {
        $checkoutKey = $this->checkoutKey($label);
        $found = OrderDetail::query()->where('checkout_key', $checkoutKey)->first();

        if ($found !== null) {
            return $found->order_id;
        }

        $user = User::query()->findOrFail($person->user_id);
        app(TermsAcceptance::class)->accept($user); // people who place sample orders have accepted the terms; the others see the terms page

        return $this->asClient($person, function () use ($person, $items, $checkoutKey): int {
            $cart = app(ContractCart::class);

            foreach ($items as [$variant, $quantity]) {
                $cart->add($variant->getKey(), $quantity);
            }

            $choice = collect(app(DeliveryRules::class)->choicesFor($person))->first(fn ($candidate): bool => ! $candidate->needsAddress)
                ?? throw new RuntimeException('The person has no delivery choice.');

            return app(Checkout::class)->place($person->getKey(), $choice->key, [], $checkoutKey)->order_id;
        });
    }

    private function approve(int $orderId, Membership $admin): void
    {
        if ($this->state($orderId) === OrderState::AwaitingApproval) {
            $this->asClient($admin, fn () => app(OrderApprovals::class)->approve($orderId, $admin, 'Demo approval'));
        }
    }

    /**
     * Places an order, approves it, and moves it through a made-up shipment to delivered, 16 days
     * ago (the clock is set back for these steps), then runs the contract's billing so a draft
     * invoice exists. No ShipStation call is made.
     *
     * @param  list<array{0: ProductVariant, 1: int}>  $items
     */
    private function delivered(string $label, Membership $person, Membership $admin, array $items): void
    {
        $this->backdated(16, function () use ($label, $person, $admin, $items): void {
            $orderId = $this->order($label, $person, $items);
            $this->approve($orderId, $admin);

            // Recording a shipment updates the order lines. Lunar's activity log then reads each line's tax
            // breakdown as Lunar writes it (with a currency_code), but checkout writes its own shape without
            // one, so the update fails. Skipped, not worked around: a code change in checkout is needed.
            if (! str_contains((string) DB::table('lunar_order_lines')->where('order_id', $orderId)->value('tax_breakdown'), 'currency_code')) {
                $this->skipped[] = "Order #{$orderId} stays approved: shipping and delivery are skipped, so there is no draft invoice. ShipmentRecorder fails on lines that checkout wrote (their tax breakdown has no currency_code).";

                return;
            }

            $states = app(OrderStates::class);
            $system = OrderActor::system('Demo data');

            if ($this->state($orderId) === OrderState::Approved) {
                $dispatch = new ShipStationDispatch;
                $dispatch->forceFill([
                    'order_id' => $orderId, 'batch' => ShipStationOrders::FIRST_BATCH, 'order_key' => ShipStationDispatch::keyFor($orderId, ShipStationOrders::FIRST_BATCH),
                    'shipstation_order_id' => 8_000_000 + $orderId, 'store_id' => 'demo', 'status' => ShipStationDispatch::SENT, 'attempts' => 1, 'sent_at' => now(),
                ])->save();
                $states->move($orderId, OrderState::SentToShipstation, $system, 'Demo data: made-up dispatch');
            }

            if ($this->state($orderId) === OrderState::SentToShipstation) {
                $dispatch = ShipStationDispatch::query()->where('order_id', $orderId)->firstOrFail();
                $units = OrderLine::query()->where('order_id', $orderId)->where('line_type', 'product')->orderBy('id')->get()
                    ->map(fn (OrderLine $line): array => ['key' => (string) $line->getKey(), 'quantity' => (int) $line->quantity])->all();
                app(ShipmentRecorder::class)->record(new ShipStationShipment(
                    9_000_000 + $orderId, (int) $dispatch->shipstation_order_id, $dispatch->order_key, 'DEMO'.str_pad((string) $orderId, 8, '0', STR_PAD_LEFT), 'australia_post', now('Australia/Sydney')->toDateString(), false, $units,
                ), $dispatch);
            }

            if ($this->state($orderId) === OrderState::Shipped) {
                $states->move($orderId, OrderState::Delivered, $system, 'Demo data: delivered');
            }
        });

        if ($this->state($this->orderIdFor($label)) === OrderState::Delivered) {
            app(InvoiceGenerator::class)->run();
        }

    }

    private function orderIdFor(string $label): int
    {
        return (int) OrderDetail::query()->where('checkout_key', $this->checkoutKey($label))->value('order_id');
    }

    private function state(int $orderId): OrderState
    {
        return OrderDetail::query()->where('order_id', $orderId)->firstOrFail()->state;
    }

    /** The same label always gives the same checkout key, so an order is never placed twice. */
    private function checkoutKey(string $label): string
    {
        $hex = md5('demo-order-'.app(ContractContext::class)->id().'-'.$label);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    // ------------------------------------------------------------------ report

    private function report(): void
    {
        $out = $this->command;

        if ($out === null) {
            return;
        }

        $out->newLine();
        $out->info('Demo data is ready.');

        if ($this->created === []) {
            $out->line('No new people were made, so there is no new password. To set a new password for every demo person, run again with DEMO_RESET_PASSWORDS=1.');
        } else {
            $out->line('Sign-in details. Shown once and never saved. Every demo person shares this password:');
            $out->line('Password: '.$this->password);
            $out->table(['Role', 'Name', 'Email'], $this->created);
        }

        if ($this->superAdminKey !== null) {
            $out->line('Super admin authenticator key (add it by hand to an authenticator app, then sign in with its 6-digit code): '.$this->superAdminKey);
        }

        $out->line('Client people are asked to set up an authenticator app on their first sign-in.');
        $out->warn('Stripe: no keys are set. Sign in as the super admin and enter Stripe TEST keys on the Integrations page before the "Demo Employee Pays" card checkout works.');
        foreach ($this->skipped as $note) {
            $out->warn('Skipped: '.$note);
        }

        $out->line('Returns are not seeded: the returns feature is not on main yet.');
    }
}
