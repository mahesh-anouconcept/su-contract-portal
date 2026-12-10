<?php

namespace App\Support;

use App\Enums\AustralianState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Australian address suggestions from G-NAF, held in our own database (task 12D, option A).
 * Reads only the public G-NAF tables, never contract or personal data.
 *
 * - At least 4 characters, at most 10 results, a prefix search on an indexed key.
 * - Each search has a time budget (a transaction-local statement timeout).
 * - Searches are limited per signed-in person; over the limit, nothing is returned.
 *
 * The search key is the address in capitals, punctuation removed and full street type words
 * shortened the way G-NAF does (STREET → ST), so "12 Smith Street Parr" and "12 smith st parr"
 * find the same addresses. The import builds stored keys with the same function.
 */
final class AddressSuggestions
{
    public const MIN_LENGTH = 4;

    public const MAX_RESULTS = 10;

    public const PER_MINUTE = 30;

    public const TIME_BUDGET_MS = 500;

    /**
     * @return array<string, string> G-NAF id => the address on one line
     */
    public function search(string $typed, string $who): array
    {
        $limiter = 'address-suggestions:'.$who;

        if (RateLimiter::tooManyAttempts($limiter, self::PER_MINUTE)) {
            return [];
        }

        $key = self::key($typed, $this->streetTypes());

        if (mb_strlen($key) < self::MIN_LENGTH) {
            return [];
        }

        RateLimiter::hit($limiter);

        return DB::transaction(function () use ($key): array {
            DB::select("select set_config('statement_timeout', ?, true)", [(string) self::TIME_BUDGET_MS]);

            return DB::table('gnaf_addresses')
                ->where('search_key', 'like', $key.'%')
                ->orderBy('search_key')
                ->limit(self::MAX_RESULTS)
                ->get(['gnaf_pid', 'line_one', 'suburb', 'state', 'postcode'])
                ->mapWithKeys(fn (object $row): array => [(string) $row->gnaf_pid => self::oneLine((array) $row)])
                ->all();
        });
    }

    /**
     * One G-NAF address's fields, or null.
     *
     * @return array{gnaf_pid: string, line_one: string, suburb: string, state: string, postcode: string}|null
     */
    public function find(string $gnafPid): ?array
    {
        $row = DB::table('gnaf_addresses')->where('gnaf_pid', $gnafPid)->first(['gnaf_pid', 'line_one', 'suburb', 'state', 'postcode']);

        /** @var array{gnaf_pid: string, line_one: string, suburb: string, state: string, postcode: string}|null */
        return $row === null ? null : (array) $row;
    }

    /**
     * Does G-NAF know this suburb in this state with this postcode? Always true until G-NAF has
     * been imported, so manual entry still works on a fresh install.
     */
    public function suburbExists(string $suburb, AustralianState $state, string $postcode): bool
    {
        if (! DB::table('gnaf_suburbs')->exists()) {
            return true;
        }

        return DB::table('gnaf_suburbs')
            ->where('name', mb_strtoupper(trim($suburb)))
            ->where('state', $state->value)
            ->where('postcode', $postcode)
            ->exists();
    }

    /**
     * The normalised search key for some address text.
     *
     * @param  array<string, string>  $streetTypes  full word => abbreviation
     */
    public static function key(string $text, array $streetTypes): string
    {
        $text = mb_strtoupper(str_replace(["'", '’'], '', $text));
        $text = (string) preg_replace('/[^A-Z0-9\/-]+/', ' ', $text);
        $words = array_filter(explode(' ', $text), fn (string $word): bool => $word !== '');

        return mb_substr(implode(' ', array_map(fn (string $word): string => $streetTypes[$word] ?? $word, $words)), 0, 250);
    }

    /** @param  array{line_one: string, suburb: string, state: string, postcode: string}  $address */
    public static function oneLine(array $address): string
    {
        return "{$address['line_one']}, {$address['suburb']} {$address['state']} {$address['postcode']}";
    }

    /** @return array<string, string> full street type word => abbreviation */
    private function streetTypes(): array
    {
        /** @var array<string, string> */
        return DB::table('gnaf_street_types')->pluck('abbreviation', 'code')->all();
    }
}
