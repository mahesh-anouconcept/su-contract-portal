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
use App\ContractEngine\AccountTree;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\DeliveryRules;
use App\ContractEngine\PersonAddresses;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Enums\OrderState;
use App\Invoicing\BusinessDetailsStore;
use App\Invoicing\InvoiceGenerator;
use App\Invoicing\InvoiceSender;
use App\Lunar\Cart\ContractCart;
use App\Lunar\Models\ContractProduct;
use App\Lunar\Models\OrderLine;
use App\Lunar\Models\Product;
use App\Lunar\Models\ProductVariant;
use App\Lunar\ReferenceData;
use App\Lunar\Staff\ContractCatalogueWrites;
use App\Lunar\Staff\OptionWrites;
use App\Lunar\Staff\ProductWrites;
use App\Lunar\Staff\StockWrites;
use App\Lunar\Staff\VariantWrites;
use App\Models\Account;
use App\Models\AllowanceGroup;
use App\Models\BusinessDetails;
use App\Models\ClientRole;
use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\IntegrationSetting;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\PersonAddress;
use App\Models\RefundRequest;
use App\Models\Role;
use App\Models\Shipment;
use App\Models\ShipStationDispatch;
use App\Models\ShipStationSyncState;
use App\Models\User;
use App\Orders\Checkout;
use App\Orders\OrderActor;
use App\Orders\OrderApprovals;
use App\Orders\OrderStates;
use App\Payments\PaymentIntentService;
use App\Payments\RefundSender;
use App\Payments\StripeEventProcessor;
use App\Returns\ReturnCompletion;
use App\Returns\ReturnRequests;
use App\Settings\Integrations;
use App\Shipping\Data\ShipStationShipment;
use App\Shipping\DeliveredSweep;
use App\Shipping\Ports\ShipStationApi;
use App\Shipping\ShipmentSync;
use App\Shipping\ShipStationOrders;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Lunar\Admin\Models\Staff;
use Lunar\FieldTypes\Number;
use Lunar\Models\Channel;
use Lunar\Models\ProductOption;
use Lunar\Models\ProductOptionValue;
use Lunar\Models\ProductType;
use PragmaRX\Google2FAQRCode\Google2FA;
use RuntimeException;
use Spatie\LaravelBlink\BlinkFacade as Blink;
use Stripe\ApiRequestor;
use Stripe\Event;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Tests\Support\FakeStripe;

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
            'name' => 'Demo Employer Pays', 'primary' => '#1F3A5F', 'accent' => '#8FB949', 'payer' => 'employer', 'cycle' => 14, 'approver' => 'client_admin', 'who_orders' => 'both',
            'admin' => ['Erin Employer', 'admin.employer'], 'employees' => [['Alex Employer', 'alex.employer'], ['Sam Employer', 'sam.employer']],
            'prices' => ['polo' => 2800, 'trousers' => 4500, 'vest' => 2200, 'cap' => 1500],
            'address' => ['Head office', '1 Harris Street', 'Pyrmont', 'NSW', '2009'],
            'branch' => ['Parramatta branch', '2 Macquarie Street', 'Parramatta', 'NSW', '2150'],
        ],
        'allowance' => [
            'name' => 'Demo Allowance', 'primary' => '#7A2E2E', 'accent' => '#E0A030', 'payer' => 'allowance', 'cycle' => 30, 'approver' => 'none', 'who_orders' => 'people',
            'admin' => ['Alana Allowance', 'admin.allowance'], 'employees' => [['Casey Allowance', 'casey.allowance'], ['Jordan Allowance', 'jordan.allowance']],
            'prices' => ['polo' => 2600, 'trousers' => 4300, 'cap' => 1400],
            'address' => ['Head office', '10 Collins Street', 'Melbourne', 'VIC', '3000'],
            'branch' => ['Richmond branch', '20 Swan Street', 'Richmond', 'VIC', '3121'],
        ],
        'employee' => [
            'name' => 'Demo Employee Pays', 'primary' => '#2E5E3E', 'accent' => '#2E86AB', 'payer' => 'person', 'cycle' => 30, 'approver' => 'none', 'who_orders' => 'people',
            'admin' => ['Eli Employee', 'admin.employee'], 'employees' => [['Riley Employee', 'riley.employee'], ['Taylor Employee', 'taylor.employee']],
            'prices' => ['polo' => 2400, 'trousers' => 4100, 'vest' => 2000, 'cap' => 1300],
            'address' => ['Head office', '5 Queen Street', 'Brisbane City', 'QLD', '4000'],
            'branch' => ['Fortitude Valley branch', '8 Brunswick Street', 'Fortitude Valley', 'QLD', '4006'],
        ],
    ];

    /** How many days ago the demo contracts went live. The sample orders are spread over the days since. */
    private const CONTRACT_AGE_DAYS = 65;

    /**
     * The sample orders of each contract. `who` is the employee's number (0 or 1) or `admin`; `items` are product, size, units;
     * `ago` is the day the order was placed (days before today); `to` is how far it goes: placed, sent, shipped, delivered;
     * `shipped` is the day it shipped (an order is delivered 10 days after, as the delivery sweep decides); `return` is a
     * return on a delivered order: the day it is finished, and the units as product, size, who paid (`funded` or `card`), units.
     * A card order is paid (through the Stripe payment event) unless `unpaid` is set. An order that waits for approval is
     * approved by the client admin unless `to` is `placed` for a contract with approval.
     */
    private const ORDERS = [
        'employer' => [
            'employer-1' => ['who' => 0, 'items' => [['polo', 'M', 2]], 'ago' => 2, 'to' => 'placed'], // waits for the client admin
            'employer-2' => ['who' => 1, 'items' => [['trousers', '34', 1], ['cap', 'One size', 1]], 'ago' => 3, 'to' => 'approved'],
            'employer-3' => ['who' => 0, 'items' => [['vest', 'L', 2]], 'ago' => 6, 'to' => 'sent'],
            'employer-4' => ['who' => 1, 'items' => [['polo', 'L', 1], ['cap', 'One size', 2]], 'ago' => 9, 'to' => 'shipped', 'shipped' => 4],
            'employer-5' => ['who' => 0, 'items' => [['trousers', '32', 1]], 'ago' => 20, 'to' => 'delivered', 'shipped' => 14],
            'employer-6' => ['who' => 1, 'items' => [['polo', 'M', 3]], 'ago' => 45, 'to' => 'delivered', 'shipped' => 40], // billed in the invoice run
            'employer-7' => ['who' => 0, 'items' => [['polo', 'S', 2], ['vest', 'M', 1]], 'ago' => 28, 'to' => 'delivered', 'shipped' => 20, 'return' => [8, [['polo', 'S', 'funded', 1], ['vest', 'M', 'funded', 1]]]],
        ],
        'allowance' => [
            'allowance-1' => ['who' => 0, 'items' => [['polo', 'L', 2]], 'ago' => 1, 'to' => 'placed'], // both units come from the allowance
            'allowance-2' => ['who' => 0, 'items' => [['polo', 'M', 1], ['cap', 'One size', 2]], 'ago' => 0, 'to' => 'placed', 'unpaid' => true], // the caps wait for the card
            'allowance-3' => ['who' => 'admin', 'items' => [['polo', 'M', 2], ['cap', 'One size', 1]], 'ago' => 55, 'to' => 'delivered', 'shipped' => 50], // billed in the invoice run
            'allowance-4' => ['who' => 1, 'items' => [['polo', 'S', 2], ['cap', 'One size', 2]], 'ago' => 30, 'to' => 'delivered', 'shipped' => 25, 'return' => [12, [['polo', 'S', 'funded', 1], ['cap', 'One size', 'card', 1]]]], // split refund
        ],
        'employee' => [
            'employee-1' => ['who' => 0, 'items' => [['polo', 'M', 1], ['cap', 'One size', 1]], 'ago' => 1, 'to' => 'placed'],
            'employee-2' => ['who' => 1, 'items' => [['trousers', '36', 1]], 'ago' => 8, 'to' => 'shipped', 'shipped' => 4],
            'employee-3' => ['who' => 0, 'items' => [['vest', 'L', 1], ['cap', 'One size', 1]], 'ago' => 30, 'to' => 'delivered', 'shipped' => 25, 'return' => [12, [['vest', 'L', 'card', 1], ['cap', 'One size', 'card', 1]]]],
            'employee-4' => ['who' => 1, 'items' => [['polo', 'L', 1]], 'ago' => 0, 'to' => 'placed', 'unpaid' => true],
        ],
    ];

    /** Global demo products: key => [name, option values, base SKU, base price in cents]. */
    private const PRODUCTS = [
        'polo' => ['Demo Polo shirt', ['S', 'M', 'L', 'XL'], 'DEMO-POLO', 3200],
        'trousers' => ['Demo Work trousers', ['32', '34', '36'], 'DEMO-TROU', 5000],
        'vest' => ['Demo Hi-vis vest', ['M', 'L', 'XL'], 'DEMO-VEST', 2500],
        'cap' => ['Demo Cap', ['One size'], 'DEMO-CAP', 1800],
    ];

    private string $password = '';

    private bool $resetPasswords = false;

    /** @var list<array{0: string, 1: string, 2: string}> role, name, email: people made in this run, for the printed list */
    private array $created = [];

    private ?string $superAdminKey = null;

    private ?Staff $staff = null;

    /** @var list<string> steps that could not be done through the app's services, for the printed report */
    private array $skipped = [];

    /** The real "now" of this run: the sample history is laid out in days before it. */
    private CarbonImmutable $today;

    private ?DemoShipStationApi $shipStation = null;

    private ?FakeStripe $stripe = null;

    /** @var array<string, mixed> the Stripe settings the app had before the fake was put in */
    private array $stripeConfig = [];

    /** @var array<string, mixed>|null the shipment poll's bookmark as it was before this run (null: there was none) */
    private ?array $syncBefore = null;

    /** Whether installFakes() ran, so only a bookmark this run really captured is ever restored. */
    private bool $bookmarkCaptured = false;

    /** @var list<string> the ShipStation settings this run saved, removed again at the end */
    private array $madeSettings = [];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('The demo seeder only runs in the local and testing environments. It was refused here.');
        }

        if (! class_exists(FakeStripe::class)) {
            throw new RuntimeException('The demo seeder needs the development packages (the test Stripe fake). Run composer install without --no-dev.');
        }

        $this->refuseOldDemoData();

        $this->password = Str::random(20);
        $this->resetPasswords = filter_var(getenv('DEMO_RESET_PASSWORDS'), FILTER_VALIDATE_BOOLEAN);

        $realNotifications = Notification::getFacadeRoot();
        $defaultGuard = Auth::getDefaultDriver();
        $now = Carbon::getTestNow();
        $this->today = CarbonImmutable::now();
        Notification::fake(); // no email leaves, and the invitation links can be read back

        try {
            $this->build();
        } finally {
            try {
                $this->removeFakes();
            } finally {
                // Whatever happened above, the clock, notifications, contract context and sign-in go back as they were.
                Carbon::setTestNow($now);
                CarbonImmutable::setTestNow($now);
                Notification::swap($realNotifications);
                app(ContractContext::class)->clear();
                Auth::guard('web')->forgetUser();
                Auth::guard('staff')->forgetUser();
                Auth::shouldUse($defaultGuard);
            }
        }

        $this->report();
    }

    private function build(): void
    {
        app(ReferenceData::class)->provision();
        $this->ensureChannel();
        $this->staff = $this->superAdmin();
        $this->signInStaff();
        $this->installFakes();

        // Details an owner already entered are never overwritten. The ABN is made up: it passes the checksum and belongs to nobody we know of.
        if (! BusinessDetails::query()->exists()) {
            app(BusinessDetailsStore::class)->save([
                'legal_name' => 'Southern Uniforms Pty Ltd (demo)', 'abn' => '12345678044', 'address' => '1 Example Street, Sydney NSW 2000',
                'email' => 'accounts@'.self::DOMAIN, 'phone' => '02 9000 0000', 'payment_details' => 'Demo only. BSB 000-000, account 12345678',
            ], $this->staff);
        }

        $catalogue = $this->globalCatalogue();

        foreach (self::CONTRACTS as $key => $setup) {
            $this->contract($key, $setup, $catalogue);
        }
    }

    /**
     * Stripe and ShipStation never get a real call: Stripe's transport is the test fake (so a payment intent and a refund
     * exist in memory only), and ShipStation is a small stand-in that accepts every order and returns the shipments the
     * seeder hands it. The services above them are the real ones. ShipStation's key and store id are saved (audited) only
     * if the owner has not set them, and removed again at the end.
     */
    private function installFakes(): void
    {
        $this->syncBefore = ShipStationSyncState::query()->where('name', ShipStationSyncState::SHIPMENTS)->first()?->getAttributes();
        $this->bookmarkCaptured = true;
        $this->stripeConfig = ['secret' => config('services.stripe.secret'), 'webhook' => config('services.stripe.webhook_secret')];
        $this->stripe = FakeStripe::install();
        $this->stripe->sequence = $this->highestFakeNumber(); // ids of an earlier, stopped run stay unique
        $this->shipStation = new DemoShipStationApi;
        app()->instance(ShipStationApi::class, $this->shipStation);
    }

    /** Saves the ShipStation settings the send and the poll need, when the first order reaches them (so a run with nothing to ship saves nothing). */
    private function shipStationReady(): void
    {
        foreach (['shipstation.api_key' => ['secret', 'demo-key'], 'shipstation.api_secret' => ['secret', 'demo-secret'], 'shipstation.store_id' => ['value', '4242']] as $key => [$column, $value]) {
            if (! app(Integrations::class)->has($key)) {
                $this->signInStaff();
                $row = new IntegrationSetting;
                $row->forceFill(['key' => $key, $column => $value] + ($column === 'secret' ? ['secret_set' => true, 'secret_version' => 1] : []))->save();
                $this->madeSettings[] = $key;
                app(Integrations::class)->flush();
            }
        }

        foreach ([ShipStationOrders::class, ShipmentSync::class] as $class) {
            app()->forgetInstance($class);
        }
    }

    private function removeFakes(): void
    {
        if ($this->staff !== null) {
            $this->signInStaff();
        }

        foreach ($this->madeSettings as $key) {
            IntegrationSetting::query()->where('key', $key)->first()?->delete();
        }

        $this->madeSettings = [];
        $this->restoreSyncBookmark();
        app(Integrations::class)->flush();
        config()->set('services.stripe.secret', $this->stripeConfig['secret'] ?? null);
        config()->set('services.stripe.webhook_secret', $this->stripeConfig['webhook'] ?? null);
        ApiRequestor::setHttpClient(CurlClient::instance()); // Stripe's own default transport again
        app()->forgetInstance(StripeClient::class);
        app()->forgetInstance(ShipStationApi::class);

        foreach ([ShipStationOrders::class, ShipmentSync::class] as $class) {
            app()->forgetInstance($class);
        }

        $this->stripe = null;
        $this->shipStation = null;
    }

    /** The shipment poll moves its bookmark under the backdated clock. Put it back as it was, or remove it if this run made it. */
    private function restoreSyncBookmark(): void
    {
        if (! $this->bookmarkCaptured) {
            return; // the run failed before it touched the poll, so there is nothing of ours to put back
        }

        $this->bookmarkCaptured = false;
        $row = ShipStationSyncState::query()->where('name', ShipStationSyncState::SHIPMENTS)->first();

        if ($this->syncBefore === null) {
            $row?->delete();
        } elseif ($row !== null) {
            $row->forceFill(array_diff_key($this->syncBefore, ['id' => true]))->save();
        }

        $this->syncBefore = null;
    }

    /** The highest number in the stand-in's ids (pi_fake12, re_fake13) already stored, so a later run goes on from there. */
    private function highestFakeNumber(): int
    {
        $ids = [
            ...DB::table('order_details')->where('payment_intent_id', 'like', 'pi\\_fake%')->pluck('payment_intent_id')->all(),
            ...DB::table('refund_requests')->where('stripe_refund_id', 'like', 're\\_fake%')->pluck('stripe_refund_id')->all(),
        ];

        return (int) collect($ids)->map(fn (string $id): int => (int) preg_replace('/\D/', '', $id))->max();
    }

    /**
     * Demo data from the first seeder version cannot be completed: its contract versions took effect too late for the
     * backdated orders, and its snapshots used old keys. Refuse before anything is written. Only version 1, the
     * seeder's own, is checked: a tester may publish later versions in the builder.
     */
    private function refuseOldDemoData(): void
    {
        $oldest = CarbonImmutable::now()->subDays((int) collect(self::ORDERS)->flatten(1)->max('ago'));
        $ids = DB::table('contracts')->whereIn('name', array_column(self::CONTRACTS, 'name'))->pluck('id');

        foreach (DB::table('contract_versions')->whereIn('contract_id', $ids)->where('number', 1)->get(['effective_from', 'snapshot']) as $version) {
            $snapshot = (string) json_encode(json_decode((string) $version->snapshot));

            if (CarbonImmutable::parse($version->effective_from)->greaterThan($oldest) || str_contains($snapshot, '"approvals"') || str_contains($snapshot, '"approver"')) {
                throw new RuntimeException('This database holds demo data from an older version of the demo seeder, and it cannot be finished. Nothing was changed. On a LOCAL development database only, run `herd php artisan migrate:fresh --seed`, then run the demo seeder again. Never do this on a database you want to keep.');
            }
        }
    }

    /** A fresh local database has no sales channel yet; Lunar's installer makes one on a real site. */
    private function ensureChannel(): void
    {
        if (Channel::getDefault() !== null) {
            return;
        }

        DB::transaction(function (): void {
            $channel = new Channel;
            $channel->forceFill(['name' => 'Webstore', 'handle' => 'webstore', 'default' => true, 'url' => null])->save();
            AuditRow::write($channel, 'created', null, [], $channel->fresh()?->getRawOriginal() ?? []);
        });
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

        $options = app(OptionWrites::class);
        $option = ProductOption::query()->where('handle', 'demo-size')->first() ?? $options->addOption('Demo size', 'demo-size');
        $type = ProductType::query()->orderBy('id')->firstOrFail();
        $catalogue = [];

        foreach (self::PRODUCTS as $key => [$name, $sizes, $sku, $basePrice]) {
            $product = Product::query()->get()->first(fn (Product $existing): bool => $existing->translateAttribute('name') === $name)
                ?? app(ProductWrites::class)->create(['name' => $name, 'description' => 'Demo product for hand testing.', 'status' => 'published', 'product_type_id' => $type->getKey()]);
            $variants = [];

            foreach ($sizes as $size) {
                $value = ProductOptionValue::query()->where('product_option_id', $option->getKey())->get()->first(fn (ProductOptionValue $row): bool => $row->translate('name') === $size);

                if ($value === null) {
                    $value = $options->addValue((int) $option->getKey(), $size);
                }

                $code = $sku.'-'.strtoupper(str_replace(' ', '', $size));
                $variant = ProductVariant::query()->where('sku', $code)->first();

                if ($variant === null) {
                    $variant = app(VariantWrites::class)->create($product, ['sku' => $code, 'option_value_ids' => [$value->getKey()]]);
                    app(StockWrites::class)->set($variant, 500, 'Demo stock');
                }

                if ($variant->basePriceCents() === null) {
                    $attributes = $variant->attribute_data ?? collect();
                    $variant->attribute_data = $attributes->put('base_price_cents', new Number($basePrice));
                    $variant->save();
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

        // The contract went live CONTRACT_AGE_DAYS ago, so every sample order can be placed on its own day under it.
        app(ContractContext::class)->run($contract, function () use ($key, $setup, $catalogue, $contract): void {
            $this->backdated(self::CONTRACT_AGE_DAYS, function () use ($key, $setup, $catalogue, $contract): void {
                $this->branding($contract, $setup);
                $this->contractCatalogue($contract, $setup, $catalogue);
                $this->accounts($setup);
                $this->invitedAdmin($contract, $setup);
                $this->settings($key, $setup);
                $this->people($key, $contract, $setup, $catalogue);
            });
            $this->orders($key, $contract, $catalogue);
            $this->invoices($key);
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

            $account = $parent === null
                ? app(AccountTree::class)->createHeadOffice(app(ContractContext::class)->contract())
                : app(AccountTree::class)->addBranch((int) Account::query()->where('name', $parent)->value('id'), $name, $this->staff());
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

        $parts = app(ContractParts::class);

        foreach ($this->builderBlocks($key, $setup) as $part => $list) {
            $name = ContractPartName::from($part);
            $parts->save($name, $list, $this->staff(), $parts->token($name));
        }

        app(ContractPublisher::class)->publish(now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $this->staff(), $parts->stateToken());
    }

    /**
     * Runs the callback with the clock set back to this many days before today, then puts the clock back as it was.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function backdated(int $days, Closure $callback): mixed
    {
        $before = Carbon::getTestNow();
        $beforeImmutable = CarbonImmutable::getTestNow();
        $then = $this->today->subDays($days);
        Carbon::setTestNow($then);
        CarbonImmutable::setTestNow($then);

        try {
            return $callback();
        } finally {
            Carbon::setTestNow($before);
            CarbonImmutable::setTestNow($beforeImmutable);
        }
    }

    private function allowance(): void
    {
        $rules = app(AllowanceRules::class);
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
        $ordering = [
            ['type' => 'who_can_order', 'data' => ['who_orders' => $setup['who_orders'], 'order_edit_hours' => 24]],
            ['type' => 'approval', 'data' => ['mode' => $setup['approver'], 'expiry_days' => 14]],
        ];

        if ($payer === 'allowance') {
            $ordering[] = ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'cover_days' => 60]];
        }

        return [
            'basic_info' => [
                ['type' => 'client_details', 'data' => ['client_name' => $setup['name'].' Pty Ltd', 'abn' => '51 824 753 556', 'contact_name' => 'Accounts Contact', 'contact_email' => 'contact@'.$key.'.'.self::DOMAIN]],
                ['type' => 'contract_dates', 'data' => ['ends_on' => $today->addYears(2)->toDateString()]],
            ],
            'people_accounts' => [
                ['type' => 'staff_details', 'data' => ['departments' => ['Operations', 'Front of house'], 'job_titles' => [], 'employment_types' => []]],
                ['type' => 'branches', 'data' => ['label' => 'Branch']],
            ],
            'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => P::all()]]],
            'products_prices' => [['type' => 'products', 'data' => []]],
            'ordering' => $ordering,
            'payments' => [['type' => 'who_pays', 'data' => $payer === 'person' ? ['payer_model' => 'person'] : ['payer_model' => $payer, 'card_extras_allowed' => $payer === 'allowance']]],
            'delivery' => [['type' => 'delivery', 'data' => ['destinations' => ['person', 'branch'], 'default_destination' => 'person']]],
            'returns' => [['type' => 'returns', 'data' => ['return_days' => 30, 'reasons' => ['Wrong size', 'Faulty item']]]],
            'invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => $setup['cycle'], 'recipient_name' => 'Accounts', 'recipient_email' => 'accounts@'.$key.'.'.self::DOMAIN, 'payment_terms_days' => 14]]],
        ];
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
        $admin = $this->membershipOf($adminEmail) ?? throw new RuntimeException("The main admin {$adminEmail} was not invited.");
        $user = User::query()->findOrFail($admin->user_id);

        // The invitation was held until the publish (G2: a contract goes live with a main admin), and the publish sent it.
        if ($user->getAttribute('activated_at') === null && Notification::sent($user, ClientInvited::class)->isNotEmpty()) {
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
     * The main admin is invited before the first publish, which the publish needs (the invitation is held until then).
     *
     * @param  array<string, mixed>  $setup
     */
    private function invitedAdmin(Contract $contract, array $setup): void
    {
        [$adminName, $adminLocal] = $setup['admin'];
        $adminEmail = $adminLocal.'@'.self::DOMAIN;

        if ($this->membershipOf($adminEmail) === null) {
            $this->signInStaff();
            $head = (int) Account::query()->where('name', $setup['address'][0])->value('id');
            app(ClientInvitations::class)->inviteMainAdmin($contract, $adminName, $adminEmail, $head, $this->staff());
        }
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
     * The sample orders of one contract, each taken as far as its row in ORDERS says, through the real services:
     * the cart and checkout, the Stripe payment event, the client admin's approval, ShipStation's send, the shipment
     * poll, the delivery sweep, and a return with its refund. Every step is checked first, so a second run does nothing.
     *
     * @param  array<string, array{product: Product, variants: array<string, ProductVariant>}>  $catalogue
     */
    private function orders(string $key, Contract $contract, array $catalogue): void
    {
        $this->signInStaff();
        $setup = self::CONTRACTS[$key];
        $admin = $this->membershipOf($setup['admin'][1].'@'.self::DOMAIN) ?? throw new RuntimeException("The admin of {$contract->name} is missing.");
        $employees = array_map(fn (array $row): Membership => $this->membershipOf($row[1].'@'.self::DOMAIN) ?? throw new RuntimeException("{$row[0]} is missing."), $setup['employees']);

        if (collect(self::ORDERS[$key])->every(fn (array $spec, string $label): bool => ! $this->pending($label, $spec))) {
            return;
        }

        $this->withAuthenticator($admin, function () use ($key, $admin, $employees, $catalogue): void {
            foreach (self::ORDERS[$key] as $label => $spec) {
                $person = $spec['who'] === 'admin' ? $admin : $employees[$spec['who']];
                $items = array_map(fn (array $item): array => [$catalogue[$item[0]]['variants'][$item[1]], $item[2]], $spec['items']);
                $orderId = $this->order($label, $person, $items, $spec['ago']);
                $this->advance($label, $orderId, $spec, $admin, $person, $catalogue);
            }
        });
    }

    /**
     * Is there still something to do for this order? (A run that has nothing to do changes nothing at all, not even a temporary secret.)
     *
     * @param  array<string, mixed>  $spec
     */
    private function pending(string $label, array $spec): bool
    {
        $id = $this->orderIdFor($label);

        if ($id === 0) {
            return true;
        }

        $state = $this->state($id);
        $waiting = [OrderState::AwaitingPayment, OrderState::AwaitingApproval];
        $until = match ($spec['to']) {
            'placed' => ($spec['unpaid'] ?? false) ? [] : [OrderState::AwaitingPayment],
            'approved' => $waiting,
            'sent' => [...$waiting, OrderState::Approved],
            'shipped' => [...$waiting, OrderState::Approved, OrderState::SentToShipstation],
            default => [...$waiting, OrderState::Approved, OrderState::SentToShipstation, OrderState::Shipped],
        };

        return in_array($state, $until, true) || (isset($spec['return']) && $this->returnUnfinished($id));
    }

    /** No return yet, or one that is not completed, or a refund of it that is not done. */
    private function returnUnfinished(int $orderId): bool
    {
        $return = OrderReturn::query()->where('order_id', $orderId)->first();

        return $return === null || $return->status !== OrderReturn::COMPLETED
            || RefundRequest::query()->where('order_id', $orderId)->where('status', 'pending')->exists();
    }

    /**
     * Takes a placed order as far as the row says.
     *
     * @param  array<string, mixed>  $spec
     * @param  array<string, array{product: Product, variants: array<string, ProductVariant>}>  $catalogue
     */
    private function advance(string $label, int $orderId, array $spec, Membership $admin, Membership $person, array $catalogue): void
    {
        $to = (string) $spec['to'];
        $ago = (int) $spec['ago'];

        if ($this->state($orderId) === OrderState::AwaitingPayment && ! ($spec['unpaid'] ?? false)) {
            $this->backdated($ago, fn () => $this->pay($orderId));
        }

        if ($to === 'placed') {
            return;
        }

        if ($this->state($orderId) === OrderState::AwaitingApproval) {
            $this->backdated($ago, fn () => $this->asClient($admin, fn () => app(OrderApprovals::class)->approve($orderId, $admin, 'Demo approval')));
        }

        if ($to === 'approved') {
            return;
        }

        if ($this->state($orderId) === OrderState::Approved) {
            $this->shipStationReady();
            $this->backdated($ago, fn () => app(ShipStationOrders::class)->push($orderId) || $this->gap("Order #{$orderId} was not accepted by the ShipStation stand-in."));
        }

        if ($to === 'sent') {
            return;
        }

        $shipped = (int) $spec['shipped'];

        if ($this->state($orderId) === OrderState::SentToShipstation) {
            $this->backdated($shipped, fn () => $this->ship($orderId));
        }

        if ($to === 'shipped') {
            return;
        }

        $deliveredAgo = $shipped - DeliveredSweep::DAYS;

        if ($this->state($orderId) === OrderState::Shipped) {
            // The delivery sweep runs for every contract, so only this order is moved, the way the sweep moves it.
            $this->backdated($deliveredAgo, fn () => app(OrderStates::class)->move($orderId, OrderState::Delivered, OrderActor::system('delivery sweep'), 'No tracking confirmation: '.DeliveredSweep::DAYS.' days after the last shipment'));
        }

        if (isset($spec['return']) && $this->state($orderId) === OrderState::Delivered && $this->returnUnfinished($orderId)) {
            [$returnedAgo, $units] = $spec['return'];
            $this->backdated((int) $returnedAgo, fn () => $this->giveBack($orderId, $person, $units, $catalogue));
        }
    }

    private function gap(string $note): bool
    {
        $this->skipped[] = $note;

        return false;
    }

    /**
     * Places an order through the real cart and checkout, as the person it is for, on the day it is meant to be placed.
     * Returns the order id.
     *
     * @param  list<array{0: ProductVariant, 1: int}>  $items
     */
    private function order(string $label, Membership $person, array $items, int $ago): int
    {
        $checkoutKey = $this->checkoutKey($label);
        $found = OrderDetail::query()->where('checkout_key', $checkoutKey)->first();

        if ($found !== null) {
            return $found->order_id;
        }

        $user = User::query()->findOrFail($person->user_id);
        app(TermsAcceptance::class)->accept($user); // people who place sample orders have accepted the terms; the others see the terms page

        return $this->backdated($ago, fn (): int => $this->asClient($person, function () use ($person, $items, $checkoutKey): int {
            $cart = app(ContractCart::class);

            foreach ($items as [$variant, $quantity]) {
                $cart->add($variant->getKey(), $quantity);
            }

            $choice = collect(app(DeliveryRules::class)->choicesFor($person))->first(fn ($candidate): bool => ! $candidate->needsAddress)
                ?? throw new RuntimeException('The person has no delivery choice.');

            return app(Checkout::class)->place($person->getKey(), $choice->key, [], $checkoutKey)->order_id;
        }));
    }

    /** Stripe says the card payment worked: the same verified-event path the real webhook uses. */
    private function pay(int $orderId): void
    {
        $order = OrderDetail::query()->where('order_id', $orderId)->firstOrFail();
        // A run that stopped before the intent was stored leaves none: open it the way the payment page does.
        $intent = $order->payment_intent_id ?? app(PaymentIntentService::class)->forOrder($orderId)->id;
        $cents = (int) $order->card_total_cents;

        if ($this->stripe !== null) {
            $this->stripe->intents[$intent]['status'] = 'succeeded';
            $this->stripe->intents[$intent]['amount_received'] = $cents;
        }

        app(StripeEventProcessor::class)->handle(Event::constructFrom([
            'id' => 'evt_demo_paid_'.$orderId, 'object' => 'event', 'type' => 'payment_intent.succeeded', 'livemode' => false,
            'data' => ['object' => [
                'id' => $intent, 'object' => 'payment_intent', 'amount' => $cents, 'amount_received' => $cents, 'currency' => 'aud', 'status' => 'succeeded',
                'metadata' => ['order_id' => (string) $orderId, 'contract_id' => (string) app(ContractContext::class)->id()],
            ]],
        ]));
    }

    /** ShipStation reports one shipment holding every unit; the real poll records it. */
    private function ship(int $orderId): void
    {
        $dispatch = ShipStationDispatch::query()->where('order_id', $orderId)->firstOrFail();
        $units = OrderLine::query()->where('order_id', $orderId)->where('line_type', 'product')->orderBy('id')->get()
            ->map(fn (OrderLine $line): array => ['key' => (string) $line->getKey(), 'quantity' => (int) $line->quantity])->all();
        $shipStation = $this->shipStation ?? throw new RuntimeException('The ShipStation stand-in is not set up.');
        $shipStation->shipments = [new ShipStationShipment(
            9_000_000 + $orderId, (int) $dispatch->shipstation_order_id, $dispatch->order_key, 'DEMO'.str_pad((string) $orderId, 8, '0', STR_PAD_LEFT),
            'australia_post', now('Australia/Sydney')->toDateString(), false, $units,
        )];
        app(ShipmentSync::class)->run();
        $shipStation->shipments = [];

        if (! Shipment::query()->where('order_id', $orderId)->where('status', Shipment::APPLIED)->exists()) {
            $this->gap("Order #{$orderId}: the shipment was not applied by the shipment poll.");
        }
    }

    /**
     * The person asks for a return, staff approve it, receive the items as new and complete it. Money goes back through
     * the real refund request; the Stripe fake then accepts it, so no real refund is made.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3: int}>  $units  product, size, funded or card, count
     * @param  array<string, array{product: Product, variants: array<string, ProductVariant>}>  $catalogue
     */
    private function giveBack(int $orderId, Membership $person, array $units, array $catalogue): void
    {
        $wanted = [];

        foreach ($units as [$product, $size, $paidBy, $count]) {
            $line = OrderLine::query()->where('order_id', $orderId)->where('line_type', 'product')
                ->where('identifier', $catalogue[$product]['variants'][$size]->sku)
                ->where('payer', $paidBy === 'card' ? 'employee' : 'employer')->orderBy('id')->first()
                ?? throw new RuntimeException("Order #{$orderId} has no {$paidBy} line for {$product} {$size}.");
            $wanted[$line->getKey()] = $count;
        }

        // A run that stopped half way left the return in some middle state: take it on from there.
        $return = OrderReturn::query()->where('order_id', $orderId)->first()
            ?? $this->asClient($person, fn (): OrderReturn => app(ReturnRequests::class)->request($orderId, $person, 'change_of_mind', 'Wrong size', 'Demo return', $wanted, ReturnRequests::newToken()));
        $this->signInStaff();
        $requests = app(ReturnRequests::class);

        if ($return->status === OrderReturn::REQUESTED) {
            $return = $requests->approve($return->id, $this->staff(), 'Demo approval');
        }

        if ($return->status === OrderReturn::APPROVED) {
            $received = $return->fresh('lines')->lines->mapWithKeys(fn ($line): array => [$line->order_line_id => ['received' => $line->quantity, 'condition' => 'as_new']])->all();
            $return = $requests->receive($return->id, $received, $this->staff());
        }

        if ($return->status === OrderReturn::RECEIVED) {
            app(ReturnCompletion::class)->complete($return->id, $this->staff());
        }

        foreach (RefundRequest::query()->where('order_id', $orderId)->where('status', 'pending')->pluck('id') as $refund) {
            app(RefundSender::class)->send((int) $refund);
        }
    }

    // ---------------------------------------------------------------- invoices

    /**
     * The contract's billing run, as the daily schedule does it. The employer contract's draft is then sent (a numbered
     * invoice with a PDF); the allowance contract's draft is left for you to review and send.
     */
    private function invoices(string $key): void
    {
        $this->signInStaff();
        app(InvoiceGenerator::class)->run();

        if ($key === 'employer') {
            foreach (Invoice::query()->where('status', Invoice::DRAFT)->pluck('id') as $id) {
                app(InvoiceSender::class)->send((int) $id, $this->staff());
            }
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

    /** Says which Stripe keys the app really has (never their values). The seeded payments used a stand-in, not these keys. */
    private function reportStripe(Command $out): void
    {
        $settings = app(Integrations::class);
        $settings->flush();
        $missing = array_values(array_map(
            fn (string $key): string => Integrations::KEYS[$key]['label'],
            array_filter(['stripe.publishable_key', 'stripe.secret_key', 'stripe.webhook_secret'], fn (string $key): bool => ! $settings->has($key)),
        ));

        if ($missing === []) {
            $out->line('Stripe: all keys are set ('.$settings->stripeMode().' mode). The sample payments used a stand-in, not these keys.');
        } else {
            $out->warn('Stripe: not set: '.implode(', ', $missing).'. Sign in as the super admin and enter Stripe TEST keys on the Integrations page before the "Demo Employee Pays" card checkout works.');
        }
    }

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
        $this->reportStripe($out);

        foreach ($this->skipped as $note) {
            $out->warn('Skipped: '.$note);
        }
    }
}
