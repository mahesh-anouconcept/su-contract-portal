<?php

use App\Models\Account;
use App\Models\Contract;
use App\Providers\AppServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Stands in for a vendor model: its class name is outside the App namespace. */
class VendorStyleAccount extends Account
{
    protected $table = 'accounts';
}

beforeEach(function () {
    $this->contract = Contract::factory()->create();
    inContract($this->contract, fn () => Account::factory()->count(2)->create());
});

afterEach(function () {
    Model::preventLazyLoading(true);
});

it('refuses lazy loading of our own relations outside production', function () {
    inContract($this->contract, function () {
        Account::all()->each(fn (Account $account) => $account->contract);
    });
})->throws(LazyLoadingViolationException::class);

it('allows eager-loaded relations', function () {
    $names = inContract($this->contract, fn () => Account::with('contract')->get()->map(fn (Account $account) => $account->contract->name));

    expect($names)->toHaveCount(2);
});

it('only logs lazy loading in vendor models', function () {
    Log::spy();

    inContract($this->contract, function () {
        VendorStyleAccount::all()->each(fn (Account $account) => $account->contract);
    });

    Log::shouldHaveReceived('warning')->with('Lazy loading in vendor model', Mockery::on(fn (array $context) => $context['model'] === VendorStyleAccount::class));
});

it('does not refuse lazy loading in production', function () {
    app()->detectEnvironment(fn () => 'production');
    (new AppServiceProvider(app()))->boot();

    $count = inContract($this->contract, fn () => Account::all()->map(fn (Account $account) => $account->contract)->count());

    expect($count)->toBe(2);
});

it('logs queries from 300 ms with literals redacted and no bound values', function () {
    Log::spy();

    event(new QueryExecuted("select * from accounts where name = 'Jane Citizen' and id in (41, 42) and email = ?", ['jane@example.test'], 300, DB::connection()));

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) {
        return $message === 'Slow query'
            && array_keys($context) === ['ms', 'sql', 'fingerprint', 'connection']
            && $context['sql'] === "select * from accounts where name = '?' and id in (?, ?) and email = ?"
            && strlen($context['fingerprint']) === 64;
    });
});

it('redacts every PostgreSQL literal form', function (string $sql, string $redacted) {
    expect(AppServiceProvider::redactSql($sql))->toBe($redacted);
})->with([
    'dollar quoted' => ['select $$Jane Citizen$$', "select '?'"],
    'tagged dollar quoted' => ['select $x$Jane $$ Citizen$x$', "select '?'"],
    'escape string' => ["select E'Jane\\'s'", "select '?'"],
    'doubled quote' => ["select 'O''Brien'", "select '?'"],
    'numbers' => ['select * from t where id = 42 and price > 9.95', 'select * from t where id = ? and price > ?'],
    'identifiers untouched' => ['select "col1" from t2', 'select "col1" from t2'],
]);

it('does not log queries under 300 ms', function () {
    Log::spy();

    event(new QueryExecuted('select 1', [], 299.99, DB::connection()));

    Log::shouldNotHaveReceived('warning');
});

it('keeps a query that ran when logging fails', function () {
    Log::shouldReceive('warning')->andThrow(new RuntimeException('log disk full'));

    event(new QueryExecuted('select 1', [], 500, DB::connection()));

    expect(true)->toBeTrue();
});
