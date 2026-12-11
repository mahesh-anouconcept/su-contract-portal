<?php

use App\Auth\ClientAccess;
use App\ContractEngine\ContractVersions;
use App\Enums\OrderState;
use App\Models\Account;
use App\Models\Contract;
use App\Models\Membership;
use App\Models\OrderDetail;
use App\Models\User;
use App\Support\ContractContext;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Lunar\Admin\Models\Staff;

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
    $second = seedDemo();

    expect($first)->toContain('Password: ')
        ->and($second)->not->toContain('Password: ')
        ->and(demoCounts())->toBe($before);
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
