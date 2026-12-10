<?php

namespace App\Policies;

use App\Auth\ClientAccess;
use App\Auth\ClientMembership;
use App\Auth\ClientPermissions;
use App\Filament\Exports\TeamOrderExporter;
use App\Models\Membership;
use App\Models\User;
use App\Support\ContractContext;
use Filament\Actions\Exports\Models\Export;

/**
 * Who may download a finished export. Filament's download route runs outside the client panel's
 * access check, so this policy repeats it: the export is the person's own, they can still sign in
 * to an open contract, and they still hold the permission the export type needs. An exporter that
 * is not listed here is refused.
 */
class ExportPolicy
{
    /** @var array<class-string, string> */
    private const PERMISSION = [
        TeamOrderExporter::class => ClientPermissions::VIEW_ORDERS,
    ];

    public function view(mixed $user, Export $export): bool
    {
        $permission = self::PERMISSION[$export->exporter] ?? null;

        if (! $user instanceof User || $permission === null || $export->user_id !== $user->getKey()) {
            return false;
        }

        $contract = ClientMembership::openContractOf($user);

        if ($contract === null) {
            return false;
        }

        return app(ContractContext::class)->run($contract, function () use ($user, $permission): bool {
            $member = Membership::query()->where('user_id', $user->getKey())->first();

            return $member !== null && app(ClientAccess::class)->can($member, $permission);
        });
    }
}
