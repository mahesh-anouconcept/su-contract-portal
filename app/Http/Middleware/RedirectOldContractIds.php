<?php

namespace App\Http\Middleware;

use App\Auth\StaffContracts;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Old staff addresses named a contract by its numeric id (`?contract=12`, `?contractId=12`). They
 * get a permanent redirect to the same address with the contract's slug. The contract is looked up
 * only among the contracts the signed-in person may see, so an unreachable contract (or a missing
 * one) is a plain 404 and no slug is ever shown for it. Slugs always hold a letter, so a
 * digits-only value is always an old id. Runs after the staff access gate, so only signed-in staff get here.
 */
final class RedirectOldContractIds
{
    /** The query-string names that used to hold a contract id. */
    private const PARAMS = ['contract', 'contractId'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') || $request->hasHeader('X-Livewire')) {
            return $next($request);
        }

        foreach (self::PARAMS as $param) {
            $asked = $request->query($param);

            if (! is_string($asked) || ! ctype_digit($asked)) {
                continue;
            }

            $contract = StaffContracts::find($asked);
            abort_if($contract === null, 404);

            return new RedirectResponse($request->fullUrlWithQuery(['contractId' => null, 'contract' => $contract->slug]), 301);
        }

        return $next($request);
    }
}
