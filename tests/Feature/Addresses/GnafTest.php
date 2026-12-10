<?php

use App\Enums\AustralianState;
use App\Support\AddressSuggestions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

function importFixture(): void
{
    test()->artisan('gnaf:import', ['directory' => __DIR__.'/fixtures/gnaf', '--chunk' => 100])->assertSuccessful();
}

it('imports only current principal addresses with a street number in the right state', function () {
    importFixture();

    expect(DB::table('gnaf_addresses')->orderBy('gnaf_pid')->pluck('line_one', 'gnaf_pid')->all())->toBe([
        'GANSW1' => '12 Smith Street',
        'GANSW2' => '3/12 Smith Street',
        'GANSW5' => '100 George Street North',
        'GANSW8' => '200 Pitt Road',
    ])->and(DB::table('gnaf_suburbs')->count())->toBe(2)
        ->and(DB::table('gnaf_street_types')->count())->toBe(2);
});

it('reloads cleanly and refuses a missing folder or a folder with no addresses', function () {
    importFixture();
    importFixture();
    expect(DB::table('gnaf_addresses')->count())->toBe(4);

    $this->artisan('gnaf:import', ['directory' => __DIR__.'/nowhere'])->assertFailed();
    $this->artisan('gnaf:import', ['directory' => base_path('config')])->assertFailed();
    expect(DB::table('gnaf_addresses')->count())->toBe(4);
});

it('suggests matching addresses, matching street types either way', function () {
    importFixture();
    $search = app(AddressSuggestions::class);

    expect($search->search('12 smith street parra', 'u:1'))->toBe(['GANSW1' => '12 Smith Street, Parramatta NSW 2150'])
        ->and(array_keys($search->search('12 Smith St', 'u:2')))->toBe(['GANSW1'])
        ->and(array_keys($search->search('100 george st', 'u:3')))->toBe(['GANSW5'])
        ->and($search->search('999 nowhere', 'u:4'))->toBe([]);
});

it('needs 4 characters, returns at most 10 well-formed results, and ignores wildcards', function () {
    importFixture();
    foreach (range(1, 15) as $n) {
        DB::table('gnaf_addresses')->insert(['gnaf_pid' => "GAX{$n}", 'line_one' => "{$n} Max Street", 'suburb' => 'Testville', 'state' => 'NSW', 'postcode' => '2000', 'search_key' => AddressSuggestions::key("{$n} Max Street, Testville NSW 2000", [])]);
    }
    $search = app(AddressSuggestions::class);

    expect($search->search('12 ', 'u:1'))->toBe([])
        ->and($search->search('%%%%', 'u:1'))->toBe([])
        ->and($search->search('_ax_', 'u:1'))->toBe([]);

    DB::table('gnaf_addresses')->update(['search_key' => DB::raw("'1 MAX ' || gnaf_pid")]);
    $found = $search->search('1 MAX', 'u:2');
    expect($found)->toHaveCount(10);
    foreach ($found as $oneLine) {
        expect($oneLine)->toMatch('/^[^,]+, [A-Za-z ]+ [A-Z]{2,3} \d{4}$/');
    }
});

it('limits searches per person and says nothing once over', function () {
    importFixture();
    $search = app(AddressSuggestions::class);

    foreach (range(1, AddressSuggestions::PER_MINUTE) as $unused) {
        $search->search('12 smith', 'u:1');
    }

    expect($search->search('12 smith', 'u:1'))->toBe([])
        ->and($search->search('12 smith', 'u:2'))->not->toBe([]);

    RateLimiter::clear('address-suggestions:u:1');
});

it('does not touch the database once a person is over the limit', function () {
    importFixture();
    $search = app(AddressSuggestions::class);

    foreach (range(1, AddressSuggestions::PER_MINUTE) as $unused) {
        $search->search('12 smith', 'u:9');
    }

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $search->search('12 smith', 'u:9');

    expect($queries)->toBe(0);
    RateLimiter::clear('address-suggestions:u:9');
});

it('asks before importing in production', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->artisan('gnaf:import', ['directory' => __DIR__.'/fixtures/gnaf'])
        ->assertFailed();

    expect(DB::table('gnaf_addresses')->count())->toBe(0);
});

it('checks a suburb against G-NAF once imported, and accepts any before then', function () {
    $search = app(AddressSuggestions::class);
    expect($search->suburbExists('Nowhere', AustralianState::Nsw, '2150'))->toBeTrue();

    importFixture();
    expect($search->suburbExists('parramatta', AustralianState::Nsw, '2150'))->toBeTrue()
        ->and($search->suburbExists('Parramatta', AustralianState::Nsw, '2000'))->toBeFalse()
        ->and($search->suburbExists('Parramatta', AustralianState::Vic, '3000'))->toBeFalse();
});

it('does not touch contract tables', function () {
    importFixture();
    $queries = [];
    DB::listen(function ($query) use (&$queries) {
        $queries[] = $query->sql;
    });

    app(AddressSuggestions::class)->search('12 smith street', 'u:1');

    expect(collect($queries)->filter(fn ($sql) => str_contains($sql, 'contract') || str_contains($sql, 'person_addresses')))->toBeEmpty();
});
