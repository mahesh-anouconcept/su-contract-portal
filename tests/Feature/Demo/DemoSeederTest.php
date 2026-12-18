<?php

use App\Auth\ClientAccess;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractVersions;
use App\Enums\AllowanceMode;
use App\Enums\OrderState;
use App\Invoicing\BusinessDetailsStore;
use App\Lunar\Models\ProductVariant;
use App\Lunar\Models\Transaction;
use App\Models\Account;
use App\Models\AllowanceEntry;
use App\Models\BusinessDetails;
use App\Models\Contract;
use App\Models\IntegrationSetting;
use App\Models\Invoice;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\OrderReturn;
use App\Models\Shipment;
use App\Models\ShipStationSyncState;
use App\Models\User;
use App\Orders\OrderActor;
use App\Orders\OrderApprovals;
use App\Orders\OrderStates;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Lunar\Admin\Models\Staff;
use Lunar\FieldTypes\Number;

/** Runs the seeder the way the owner does and returns what it printed. */
function seedDemo(): string
{
    expect(Artisan::call('db:seed', ['--class' => DemoSeeder::class]))->toBe(0);

    return Artisan::output();
}

/** What the seeder may add, counted straight from the tables (no scopes). */
function demoCounts(): array
{
    return collect(['users', 'lunar_staff', 'contracts', 'contract_user', 'accounts', 'contract_versions', 'order_details', 'lunar_orders', 'lunar_order_lines', 'lunar_products', 'lunar_product_variants', 'lunar_prices', 'person_addresses', 'allowance_groups', 'allowance_accounts', 'invoices', 'audits'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
}

it('refuses to run outside local and testing', function (string $environment) {
    app()->detectEnvironment(fn (): string => $environment);
    $before = demoCounts();

    expect(fn () => (new DemoSeeder)->run())->toThrow(RuntimeException::class, 'only runs in the local and testing environments')
        ->and(demoCounts())->toBe($before)
        ->and(Contract::query()->count())->toBe(0);
})->with(['production', 'staging']);

it('creates nothing new when it runs a second time', function () {
    $first = seedDemo();
    $before = demoCounts();
    $basePrices = fn (): array => ProductVariant::query()->orderBy('sku')->get()
        ->map(fn (ProductVariant $variant): ?int => $variant->basePriceCents())->all();
    $expectedPrices = [1800, 3200, 3200, 3200, 3200, 5000, 5000, 5000, 2500, 2500, 2500];
    expect($basePrices())->toBe($expectedPrices);

    $second = seedDemo();

    expect($first)->toContain('Password: ')
        ->and($second)->not->toContain('Password: ')
        ->and(demoCounts())->toBe($before)
        ->and($basePrices())->toBe($expectedPrices);
});

it('backfills a missing demo base price and preserves an existing one on reseed', function () {
    seedDemo();
    $missing = ProductVariant::query()->where('sku', 'DEMO-POLO-M')->sole();
    $existing = ProductVariant::query()->where('sku', 'DEMO-POLO-L')->sole();
    $missing->attribute_data = ['example' => new Number(42)];
    $missing->save();
    $existing->attribute_data = ['base_price_cents' => new Number(3500)];
    $existing->save();

    seedDemo();

    $missing->refresh();
    expect($missing->basePriceCents())->toBe(3200)
        ->and($missing->attribute_data->get('example')->getValue())->toBe(42)
        ->and($existing->refresh()->basePriceCents())->toBe(3500);
});

it('creates exactly the listed people, contracts and orders', function () {
    seedDemo();

    expect(Contract::query()->orderBy('id')->pluck('name')->all())->toBe(['Demo Employer Pays', 'Demo Allowance', 'Demo Employee Pays'])
        ->and(Contract::query()->pluck('status')->map->value->unique()->all())->toBe(['live'])
        ->and(Staff::query()->count())->toBe(1)
        ->and(User::query()->count())->toBe(9)
        ->and(User::query()->where('email', 'not like', '%@demo.example.test')->count())->toBe(0)
        ->and(Staff::query()->pluck('email')->all())->toBe(['admin@demo.example.test']);

    foreach (Contract::query()->get() as $contract) {
        inContract($contract, function () use ($contract): void {
            expect(Membership::query()->count())->toBe(3)
                ->and(Membership::query()->where('is_main_admin', true)->count())->toBe(1)
                ->and(Account::query()->count())->toBe(2)
                ->and(DB::table('person_addresses')->where('contract_id', $contract->id)->count())->toBe(2)
                ->and(DB::table('contract_products')->where('contract_id', $contract->id)->count())->toBeBetween(3, 5)
                ->and(DB::table('lunar_prices')->where('contract_id', $contract->id)->count())->toBeGreaterThan(5);
        });
    }

    $states = fn (string $name): array => inContract(Contract::query()->where('name', $name)->firstOrFail(), fn (): array => OrderDetail::query()->orderBy('order_id')->get()->map(fn (OrderDetail $order): string => $order->state->value)->all());

    $delivered = OrderState::Delivered->value;

    expect($states('Demo Employer Pays'))->toBe([
        OrderState::AwaitingApproval->value, OrderState::Approved->value, OrderState::SentToShipstation->value, OrderState::Shipped->value, $delivered, $delivered, $delivered,
    ])
        ->and($states('Demo Allowance'))->toBe([OrderState::Approved->value, OrderState::AwaitingPayment->value, $delivered, $delivered])
        ->and($states('Demo Employee Pays'))->toBe([OrderState::Approved->value, OrderState::Shipped->value, $delivered, OrderState::AwaitingPayment->value]);

    expect(Contract::query()->orderBy('id')->pluck('brand_primary')->all())->toBe(['#1F3A5F', '#7A2E2E', '#2E5E3E'])
        ->and(DB::table('business_details')->count())->toBe(1);
});

it('keeps contract A and contract B apart', function () {
    seedDemo();
    [$a, $b] = [Contract::query()->where('name', 'Demo Employer Pays')->firstOrFail(), Contract::query()->where('name', 'Demo Allowance')->firstOrFail()];
    $inB = inContract($b, fn (): array => [
        'people' => Membership::query()->pluck('id')->all(),
        'orders' => OrderDetail::query()->pluck('order_id')->all(),
        'accounts' => Account::query()->pluck('id')->all(),
    ]);

    inContract($a, function () use ($inB): void {
        $admin = Membership::query()->where('is_main_admin', true)->firstOrFail();
        actAs($admin);

        expect(Membership::query()->whereKey($inB['people'])->count())->toBe(0)
            ->and(OrderDetail::query()->whereKey($inB['orders'])->count())->toBe(0)
            ->and(Account::query()->whereKey($inB['accounts'])->count())->toBe(0)
            ->and(app(ClientAccess::class)->visibleTo($admin)->pluck('id')->intersect($inB['people'])->all())->toBe([])
            ->and(OrderDetail::query()->count())->toBe(7);
    });

    expect(app(ContractContext::class)->has())->toBeFalse();

    // Every client-owned row the seeder wrote belongs to one of the three demo contracts.
    foreach (['contract_user', 'accounts', 'order_details', 'lunar_orders', 'lunar_order_lines', 'person_addresses', 'contract_versions'] as $table) {
        expect(DB::table($table)->whereNull('contract_id')->count())->toBe(0, $table)
            ->and(DB::table($table)->whereNotIn('contract_id', Contract::query()->pluck('id'))->count())->toBe(0, $table);
    }
});

it('prints one shared password, which works, and leaves client authenticator set-up to the people', function () {
    $output = seedDemo();
    preg_match('/Password: (\S+)/', $output, $found);
    $password = $found[1] ?? '';

    expect($password)->toHaveLength(20)
        ->and(substr_count($output, $password))->toBe(1);

    foreach (User::query()->get() as $user) {
        expect(Hash::check($password, $user->password))->toBeTrue($user->email)
            ->and($user->getAttribute('activated_at'))->not->toBeNull()
            ->and($user->getAppAuthenticationSecret())->toBeNull($user->email); // each is asked to set one up on first sign-in
    }

    $staff = Staff::query()->sole();
    expect(Hash::check($password, $staff->password))->toBeTrue()
        ->and($output)->toContain((string) $staff->getAppAuthenticationSecret())
        ->and(file_exists(base_path('.env.demo')))->toBeFalse();
});

it('gives every screen data through the real services, with nothing skipped or left behind', function () {
    $output = seedDemo();

    expect($output)->not->toContain('Skipped:')
        // ShipStation's demo settings are removed again, and no Stripe or ShipStation call was made.
        ->and(DB::table('integration_settings')->count())->toBe(0)
        ->and(DB::table('stripe_events')->count())->toBeGreaterThan(0)
        ->and(DB::table('shipments')->where('status', 'applied')->count())->toBe(8);

    // Who can order and who pays follow main's keys, and each contract has one client main admin.
    $rules = fn (string $name): array => inContract(Contract::query()->where('name', $name)->firstOrFail(), function (): array {
        $parts = app(ContractVersions::class)->live()->snapshot['parts'];
        $block = fn (string $part, string $type): array => collect($parts[$part])->firstWhere('type', $type)['data'];

        return [
            $block('payments', 'who_pays')['payer_model'], $block('ordering', 'approval')['mode'], $block('ordering', 'who_can_order')['who_orders'],
            collect($parts['ordering'])->contains('type', 'allowance'), Membership::query()->where('is_main_admin', true)->count(),
        ];
    });

    expect($rules('Demo Employer Pays'))->toBe(['employer', 'client_admin', 'both', false, 1])
        ->and($rules('Demo Allowance'))->toBe(['allowance', 'none', 'people', true, 1])
        ->and($rules('Demo Employee Pays'))->toBe(['person', 'none', 'people', false, 1]);

    // Invoices: the employer contract's invoice was sent; the allowance contract's is a draft waiting for review.
    $invoice = fn (string $name): array => inContract(Contract::query()->where('name', $name)->firstOrFail(), fn (): array => DB::table('invoices')->where('contract_id', app(ContractContext::class)->id())->pluck('status')->all());
    expect($invoice('Demo Employer Pays'))->toBe(['sent'])->and($invoice('Demo Allowance'))->toBe(['draft'])->and($invoice('Demo Employee Pays'))->toBe([]);

    // Returns: the allowance order is split (the card gets $15.40 back (a $14.00 cap plus GST), the allowance gets its unit back); the person-pays order is refunded in full.
    expect(DB::table('order_returns')->where('status', 'completed')->count())->toBe(3)
        ->and(DB::table('refund_requests')->orderBy('id')->pluck('amount_cents')->map(fn ($cents): int => (int) $cents)->all())->toBe([1540, 2200, 1430])
        ->and(DB::table('refund_requests')->pluck('status')->unique()->all())->toBe(['done']);
});

it('keeps business details the owner already entered', function () {
    $mine = new BusinessDetails;
    $mine->forceFill(['legal_name' => 'My Real Company Pty Ltd', 'abn' => '12345678044', 'address' => '9 Real Road, Sydney NSW 2000', 'email' => 'me@example.test'])->save();

    seedDemo();

    expect(BusinessDetails::query()->count())->toBe(1)
        ->and(BusinessDetails::query()->sole()->legal_name)->toBe('My Real Company Pty Ltd');
});

it('uses an ABN that passes the checksum', function () {
    seedDemo();

    expect(BusinessDetailsStore::validAbn((string) BusinessDetails::query()->sole()->abn))->toBeTrue();
});

it('leaves other contracts, the shipment bookmark and the invoice run alone', function () {
    $world = orderWorld(legacy: true);
    $orderId = orderUnderCycle($world, 14);
    $other = $world['contract'];

    inContract($other, function () use ($orderId): void {
        $approver = staffWith(['Approve:Order']);
        asStaff($approver, fn () => app(OrderApprovals::class)->approve($orderId, $approver));
        $states = app(OrderStates::class);
        $states->move($orderId, OrderState::SentToShipstation, OrderActor::system('test'));
        $states->move($orderId, OrderState::Shipped, OrderActor::system('test'));
        $shipment = new Shipment;
        $shipment->forceFill(['shipstation_shipment_id' => 1, 'order_id' => $orderId, 'ship_date' => '2026-01-01', 'status' => Shipment::APPLIED])->save();
    });

    $bookmark = ShipStationSyncState::shipments();
    $bookmark->forceFill(['cursor_at' => '2026-12-01 00:00:00', 'last_run_at' => '2026-12-02 00:00:00'])->save();
    $before = ShipStationSyncState::query()->where('name', 'shipments')->firstOrFail()->only(['cursor_at', 'last_run_at', 'last_success_at', 'last_error', 'resume_list']);

    seedDemo();

    // The long-overdue shipped order of another contract is still shipped and not billed.
    expect(inContract($other, fn (): string => OrderDetail::query()->where('order_id', $orderId)->firstOrFail()->state->value))->toBe(OrderState::Shipped->value)
        ->and(DB::table('invoices')->where('contract_id', $other->id)->count())->toBe(0)
        ->and(ShipStationSyncState::query()->where('name', 'shipments')->firstOrFail()->only(['cursor_at', 'last_run_at', 'last_success_at', 'last_error', 'resume_list']))->toEqual($before);
});

it('removes the shipment bookmark again when the seeder made it', function () {
    expect(ShipStationSyncState::query()->count())->toBe(0);

    seedDemo();

    expect(ShipStationSyncState::query()->count())->toBe(0);
});

it('puts the clock, notifications and sign-in back even when the clean-up fails', function () {
    $notifications = Notification::getFacadeRoot();
    $guard = Auth::getDefaultDriver();
    IntegrationSetting::deleting(function (): void {
        throw new RuntimeException('clean-up failed');
    });

    expect(fn () => seedDemo())->toThrow(RuntimeException::class, 'clean-up failed')
        ->and(Carbon::getTestNow())->toBeNull()
        ->and(CarbonImmutable::getTestNow())->toBeNull()
        ->and(Notification::getFacadeRoot())->toBe($notifications)
        ->and(Auth::getDefaultDriver())->toBe($guard)
        ->and(app(ContractContext::class)->has())->toBeFalse();
});

it('finishes a return that a stopped run left half done', function () {
    seedDemo();
    $orderId = DB::table('refund_requests')->orderBy('id')->value('order_id'); // the allowance contract's split return
    DB::table('refund_requests')->where('order_id', $orderId)->update(['status' => 'pending']);

    expect(seedDemo())->not->toContain('Skipped:')
        ->and(DB::table('refund_requests')->where('order_id', $orderId)->pluck('status')->unique()->all())->toBe(['done']);
});

it('finishes a return that a stopped run left at each step', function (string $stoppedAt, string $beforeStep) {
    $stop = true;
    OrderReturn::updating(function (OrderReturn $return) use (&$stop, $stoppedAt): void {
        if ($stop && $return->isDirty('status') && $return->status === $stoppedAt) {
            throw new RuntimeException('run stopped');
        }
    });

    expect(fn () => seedDemo())->toThrow(RuntimeException::class, 'run stopped')
        ->and(DB::table('order_returns')->pluck('status')->all())->toContain($beforeStep);

    $stop = false;

    expect(seedDemo())->not->toContain('Skipped:')
        ->and(DB::table('order_returns')->pluck('status')->unique()->all())->toBe(['completed'])
        ->and(DB::table('order_returns')->count())->toBe(3)
        ->and(DB::table('refund_requests')->pluck('status')->unique()->all())->toBe(['done']);
})->with([
    'stopped at requested' => [OrderReturn::APPROVED, OrderReturn::REQUESTED],
    'stopped at approved' => [OrderReturn::RECEIVED, OrderReturn::APPROVED],
    'stopped at received' => [OrderReturn::COMPLETED, OrderReturn::RECEIVED],
]);

it('resumes after a stopped run that left card orders behind', function () {
    $invoices = 0;
    Invoice::creating(function () use (&$invoices): void {
        if (++$invoices === 2) { // the allowance contract: its card order exists, the employee contract has none yet
            throw new RuntimeException('run stopped');
        }
    });

    expect(fn () => seedDemo())->toThrow(RuntimeException::class, 'run stopped')
        ->and(DB::table('order_details')->where('payment_intent_id', 'like', 'pi_fake%')->count())->toBeGreaterThan(0);

    $invoices = -100;

    expect(seedDemo())->not->toContain('Skipped:')
        ->and(DB::table('order_details')->whereNull('payment_intent_id')->where('card_total_cents', '>', 0)->count())->toBe(0)
        ->and(DB::table('order_details')->whereIn('state', ['awaiting_payment'])->count())->toBe(2);
});

it('opens a payment intent itself when a stopped run left an order without one', function () {
    $stuck = null;
    $stop = true;
    Transaction::creating(function (Transaction $payment) use (&$stuck, &$stop): void {
        if ($stop) {
            $stuck ??= $payment->order_id;

            throw new RuntimeException('run stopped');
        }
    });

    expect(fn () => seedDemo())->toThrow(RuntimeException::class, 'run stopped');
    DB::table('order_details')->where('order_id', $stuck)->update(['payment_intent_id' => null]);
    $stop = false;

    expect(seedDemo())->not->toContain('Skipped:')
        ->and(DB::table('order_details')->where('order_id', $stuck)->value('payment_intent_id'))->not->toBeNull()
        ->and(DB::table('order_details')->where('order_id', $stuck)->value('state'))->not->toBe('awaiting_payment');
});

it('refuses, before writing anything, a database from the first seeder version', function (string $damage) {
    seedDemo();
    $contract = Contract::query()->where('name', 'Demo Allowance')->firstOrFail();
    DB::statement('alter table contract_versions disable trigger user'); // append-only in real use; a first-version database is imitated here

    if ($damage === 'late') {
        DB::table('contract_versions')->where('contract_id', $contract->id)->update(['effective_from' => now()->subDays(20)]);
    } else {
        DB::table('contract_versions')->where('contract_id', $contract->id)->update(['snapshot' => DB::raw("replace(snapshot::text, '\"approval\"', '\"approvals\"')::jsonb")]);
    }

    $before = demoCounts();

    expect(fn () => seedDemo())->toThrow(RuntimeException::class, 'migrate:fresh')
        ->and(demoCounts())->toBe($before);
})->with(['version took effect too late' => ['late'], 'old snapshot keys' => ['keys']]);

it('reseeds after a tester publishes a new contract version effective today', function () {
    seedDemo();
    $contract = Contract::query()->where('name', 'Demo Allowance')->firstOrFail();
    $staff = Staff::query()->where('email', DemoSeeder::SUPER_ADMIN_EMAIL)->firstOrFail();
    app(ContractContext::class)->run($contract, function () use ($staff): void {
        asStaff($staff, fn () => app(ContractPublisher::class)->publish(
            now('Australia/Sydney')->toDateString(), AllowanceMode::NextReset, $staff, app(ContractParts::class)->stateToken(),
        ));
    });
    expect(DB::table('contract_versions')->where('contract_id', $contract->id)->count())->toBe(2);

    expect(fn () => seedDemo())->not->toThrow(RuntimeException::class);
});

it('leaves an existing shipment bookmark alone when the run fails before the fakes are set up', function () {
    ShipStationSyncState::shipments()->forceFill(['cursor_at' => '2026-12-01 00:00:00'])->save();
    Staff::creating(function (): void {
        throw new RuntimeException('early failure');
    });

    expect(fn () => seedDemo())->toThrow(RuntimeException::class, 'early failure')
        ->and(ShipStationSyncState::query()->where('name', 'shipments')->count())->toBe(1)
        ->and((string) ShipStationSyncState::query()->where('name', 'shipments')->firstOrFail()->cursor_at)->toContain('2026-12-01');
});

it('bills the right amounts and keeps card lines off the allowance invoice', function () {
    seedDemo();
    $totals = fn (string $name): array => inContract(Contract::query()->where('name', $name)->firstOrFail(), fn (): array => Invoice::query()->get()->map(fn (Invoice $invoice): array => [$invoice->status, $invoice->total_cents])->all());

    // Employer: three polos at $28.00 plus GST. Allowance: two polos at $26.00 plus GST (the card-paid cap is not billed).
    expect($totals('Demo Employer Pays'))->toBe([['sent', 9240]])
        ->and($totals('Demo Allowance'))->toBe([['draft', 5720]])
        ->and(DB::table('invoice_lines')->join('lunar_order_lines', 'lunar_order_lines.id', '=', 'invoice_lines.order_line_id')->where('lunar_order_lines.payer', 'employee')->count())->toBe(0);
});

it('gives the allowance unit back on the split return', function () {
    seedDemo();

    expect(DB::table('allowance_entries')->where('type', AllowanceEntry::RETURN)->count())->toBe(1);
});
