<?php

use App\Models\Account;
use App\Models\Contract;
use App\Providers\AppServiceProvider;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\LazyLoadingViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    $this->contract = Contract::factory()->create();
});

it('refuses lazy loading of our own relations outside production', function () {
    inContract($this->contract, fn () => Account::factory()->count(2)->create());

    inContract($this->contract, function () {
        Account::all()->each(fn (Account $account) => $account->contract);
    });
})->throws(LazyLoadingViolationException::class);

it('allows eager-loaded relations', function () {
    inContract($this->contract, fn () => Account::factory()->count(2)->create());

    $names = inContract($this->contract, fn () => Account::with('contract')->get()->map(fn (Account $account) => $account->contract->name));

    expect($names)->toHaveCount(2);
});

it('logs slow queries without their bound values', function () {
    Log::spy();

    event(new QueryExecuted('select * from accounts where name = ?', ['Secret Person'], AppServiceProvider::SLOW_QUERY_MS + 1, DB::connection()));

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $message === 'Slow query'
        && $context['sql'] === 'select * from accounts where name = ?'
        && ! str_contains(json_encode($context), 'Secret Person'));
});

it('does not log fast queries', function () {
    Log::spy();

    event(new QueryExecuted('select 1', [], AppServiceProvider::SLOW_QUERY_MS - 1, DB::connection()));

    Log::shouldNotHaveReceived('warning');
});
