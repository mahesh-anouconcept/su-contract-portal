<?php

namespace App\Filament\Staff\Pages\Concerns;

use App\Models\Contract;
use App\Support\ContractContext;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;

/**
 * For a record page (an order, bulk order, invoice, return, person or acting session) whose address is inside its
 * contract: `/admin/contracts/{contract}/<path>`. The page names the part after the contract with `pathInContract()`.
 *
 * - Links name the contract. Inside a contract address the contract is taken from the open address when a link omits it.
 * - The page loads the record and sets its contract first; `settleAddress()` then refuses (404) an address whose
 *   contract is not the record's contract, so a record never opens under another contract's address.
 * - The old address (route named `pages.old.*`, the record in the query) answers with a 302 to the new address.
 */
trait LivesInContract
{
    /** The part of the address after `/contracts/{contract}/`, for example `orders/{order}`. */
    abstract protected static function pathInContract(): string;

    public static function getRoutePath(Panel $panel): string
    {
        return '/contracts/{contract}/'.static::pathInContract();
    }

    /**
     * @param  array<string, mixed>  $parameters  the record's id (as the path names it) and, when known, `contract` (the slug)
     */
    public static function getUrl(array $parameters = [], bool $isAbsolute = true, ?string $panel = null, ?Model $tenant = null, bool $shouldGuessMissingParameters = false, ?string $configuration = null): string
    {
        $parameters['contract'] ??= self::openContractSlug();

        return parent::getUrl($parameters, $isAbsolute, $panel, $tenant, $shouldGuessMissingParameters, $configuration);
    }

    /**
     * The contract of the open page: its address names it, and a Livewire update (which has no page address) has the
     * record's contract already set in the context.
     */
    protected static function openContractSlug(): ?string
    {
        $addressed = request()->route('contract');

        return is_string($addressed) ? $addressed : (app(ContractContext::class)->has() ? app(ContractContext::class)->contract()->slug : null);
    }

    /** The record's id from the address (the path, then the old query form named by `$oldName`), or null. */
    protected function addressedId(string $name, ?string $oldName = null): ?int
    {
        $given = request()->route($name) ?? ($oldName === null ? null : request()->query($oldName));

        return is_numeric($given) ? ((int) $given ?: null) : null;
    }

    /**
     * Called once the record is found and its contract is set (on opening the page only).
     *
     * @param  array<string, int|null>  $record  the record's id by the name the path uses
     */
    protected function settleAddress(Contract $contract, array $record): void
    {
        if (request()->routeIs('*pages.old.*')) {
            throw new HttpResponseException(new RedirectResponse(static::getUrl(['contract' => $contract->slug] + array_filter($record)), 302));
        }

        // Every address of the page names its contract, so only a Livewire test mounts it with none.
        $addressed = request()->route('contract');
        abort_if(is_string($addressed) && $addressed !== $contract->slug, 404);
    }
}
