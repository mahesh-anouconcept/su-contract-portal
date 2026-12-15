<?php

namespace App\ContractEngine;

use App\Models\Contract;
use App\Models\ContractVersion;
use App\Reports\StaffInboxReader;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;

/**
 * Task G2: the contract's dates, read from the LIVE version, never from a draft (builder spec 7b, items 11 and 12).
 * - The START is the first version's effective date. There is no start-date field.
 * - The END is a rule: the Contract dates block of the live version's snapshot (Y-m-d, a Sydney date, or null).
 * A draft edit changes nothing until a version is published and has started, and a version scheduled for later takes
 * effect on its own day. Before the first version is live there is no end date, so nothing applies. A snapshot that still
 * holds an old `starts_on` is read without error: that value is ignored.
 */
final class ContractDates
{
    /** The version in force for the contract at `$at` (now by default), found inside that contract. */
    public static function liveVersion(Contract $contract, ?CarbonImmutable $at = null): ?ContractVersion
    {
        return app(ContractContext::class)->run($contract, fn (): ?ContractVersion => app(ContractVersions::class)->live($at));
    }

    /** The end date (Y-m-d) in a version's Contract dates block, or null when it has none. */
    public static function endsOn(?ContractVersion $version): ?string
    {
        return $version === null ? null : self::endsIn($version->snapshot);
    }

    /**
     * The end date in a snapshot (a version's, or one about to be frozen), or null.
     *
     * @param  array<mixed>  $snapshot
     */
    public static function endsIn(array $snapshot): ?string
    {
        foreach ($snapshot['parts']['basic_info'] ?? [] as $block) {
            if ($block['type'] === 'contract_dates') {
                return ($block['data']['ends_on'] ?? null) ?: null;
            }
        }

        return null;
    }

    /** The end date of the contract's live version, or null. */
    public static function endDateOf(Contract $contract, ?CarbonImmutable $at = null): ?string
    {
        return self::endsOn(self::liveVersion($contract, $at));
    }

    /**
     * The end dates of many contracts in one query, for staff lists that read across contracts.
     *
     * @param  iterable<Contract>  $contracts
     * @return array<int, string|null> contract id => Y-m-d end date, or null
     */
    public static function endDatesFor(iterable $contracts, ?CarbonImmutable $at = null): array
    {
        $ids = collect($contracts)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $live = app(StaffInboxReader::class)->liveVersions($ids, $at);

        return collect($ids)->mapWithKeys(fn (int $id): array => [$id => self::endsOn($live->get($id))])->all();
    }
}
