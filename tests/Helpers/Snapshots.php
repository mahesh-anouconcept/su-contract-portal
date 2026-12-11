<?php

use App\ContractEngine\ContractVersions;
use App\Enums\AllowanceMode;
use App\Models\ContractVersion;
use Lunar\Admin\Models\Staff;

/**
 * ONLY for tests of the version service and the snapshot checks themselves (ContractVersionsTest,
 * CheckoutFieldsTest), and for the few tests of the engine's deny-by-default reading of a version the
 * builder can no longer write (no who-pays block, no invoice block, no permission ceiling). Every other
 * test of an engine rule (who pays, approvals, delivery, returns, invoices) must publish with
 * publishContractVersion(), which goes through ContractParts and ContractPublisher.
 *
 * @param  array<string, mixed>|null  $parts
 * @param  array<string, int>  $windows
 */
function publishSnapshotDirect(?array $parts = null, array $windows = [], ?string $on = null, AllowanceMode $mode = AllowanceMode::NextReset, ?Staff $by = null): ContractVersion
{
    $by ??= superAdmin();

    return asStaff($by, fn () => app(ContractVersions::class)->publish(
        $parts ?? contractParts(), $windows, $on ?? now('Australia/Sydney')->toDateString(), $mode, $by,
    ));
}
