<?php

namespace App\ContractEngine;

use App\Models\Contract;
use App\Models\ContractVersion;
use App\Models\Scopes\ContractScope;
use App\Support\ContractContext;
use Carbon\CarbonImmutable;

/**
 * Task G2: the contract's start and end dates, read from the LIVE version's snapshot (the Contract dates
 * block of Basic info), never from a draft. A draft edit changes nothing until it is published and has started,
 * and a version scheduled for later takes effect on its own day. Before the first version is live there are no
 * dates, so nothing applies. Dates are Y-m-d Sydney dates, or null.
 */
final class ContractDates
{
    /** The version in force for the contract at `$at` (now by default), found inside that contract. */
    public static function liveVersion(Contract $contract, ?CarbonImmutable $at = null): ?ContractVersion
    {
        return app(ContractContext::class)->run($contract, fn (): ?ContractVersion => app(ContractVersions::class)->live($at));
    }

    /**
     * @return array{starts_on: string|null, ends_on: string|null}
     */
    public static function in(?ContractVersion $version): array
    {
        foreach ($version?->snapshot['parts']['basic_info'] ?? [] as $block) {
            if ($block['type'] === 'contract_dates') {
                return ['starts_on' => $block['data']['starts_on'] ?? null ?: null, 'ends_on' => $block['data']['ends_on'] ?? null ?: null];
            }
        }

        return ['starts_on' => null, 'ends_on' => null];
    }

    /**
     * The end dates of many contracts in one query, for staff lists that read across contracts.
     *
     * @param  iterable<Contract>  $contracts
     * @return array<int, string|null> contract id => Y-m-d end date, or null
     */
    public static function endDatesFor(iterable $contracts, ?CarbonImmutable $at = null): array
    {
        $ids = collect($contracts)->pluck('id')->all();
        $live = ContractVersion::query()->withoutGlobalScope(ContractScope::class)->whereIn('contract_id', $ids)
            ->where('effective_from', '<=', $at ?? now())->orderBy('number')->get()->keyBy('contract_id');

        return collect($ids)->mapWithKeys(fn ($id): array => [(int) $id => self::in($live->get($id))['ends_on']])->all();
    }

    /**
     * @return array{starts_on: string|null, ends_on: string|null}
     */
    public static function of(Contract $contract, ?CarbonImmutable $at = null): array
    {
        return self::in(self::liveVersion($contract, $at));
    }
}
