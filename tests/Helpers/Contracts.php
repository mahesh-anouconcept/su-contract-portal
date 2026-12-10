<?php

use App\Auth\ClientPermissions as P;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractVersions;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use Lunar\Admin\Models\Staff;

/**
 * A contract's parts with a Delivery block, the widest Access ceiling (every client permission, as a
 * version always carries one) and, optionally, one custom fields block in Ordering.
 *
 * @param  list<string>  $destinations
 * @param  list<array<string, mixed>>  $fields
 * @return array<string, mixed>
 */
function contractParts(array $destinations = ['branch'], array $fields = []): array
{
    $parts = [
        'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => P::all()]]],
        'delivery' => [['type' => 'delivery', 'data' => ['destinations' => $destinations]]],
    ];

    if ($fields !== []) {
        $parts['ordering'] = [['type' => 'custom_fields', 'data' => ['fields' => $fields]]];
    }

    return $parts;
}

/** A checkout field filled in by the person ordering. */
function orderField(string $key, string $type = 'text', bool $required = false, array $extra = []): array
{
    return ['key' => $key, 'label' => ucfirst(str_replace('_', ' ', $key)), 'type' => $type, 'filled_by' => 'orderer', 'shows_on' => ['order_form', 'invoice'], 'required' => $required, ...$extra];
}

/**
 * Publishes a version of the current contract as a super admin (signed in on the staff guard
 * just for the call). Starts today unless a Sydney date is given.
 *
 * @param  array<string, mixed>|null  $parts
 * @param  array<string, int>  $windows
 */
function publishVersion(?array $parts = null, array $windows = [], ?string $on = null, AllowanceMode $mode = AllowanceMode::NextReset, ?Staff $by = null): ContractVersion
{
    $by ??= superAdmin();

    return asStaff($by, fn () => app(ContractVersions::class)->publish(
        $parts ?? contractParts(), $windows, $on ?? now('Australia/Sydney')->toDateString(), $mode, $by,
    ));
}

/**
 * Publishes a version (starting today) whose Access ceiling is these permissions; null or an empty
 * list publishes no ceiling at all. The ceiling is read from the live version, so this is how a
 * test changes what a contract's clients may do.
 *
 * @param  list<string>|null  $permissions
 */
function setCeiling(Contract $contract, ?array $permissions): ContractVersion
{
    $parts = contractParts();
    unset($parts['client_access']);

    if ($permissions !== null) {
        $parts['client_access'] = [['type' => 'access_ceiling', 'data' => ['permissions' => $permissions]]];
    }

    return inContract($contract, fn () => publishVersion($parts));
}

/**
 * Blocks that make every part of a contract complete, keyed by part name. Overrides replace a
 * whole part's blocks.
 *
 * @param  array<string, list<array<string, mixed>>>  $overrides
 * @return array<string, list<array{type: string, data: array<string, mixed>}>>
 */
function builderBlocks(array $overrides = []): array
{
    return [
        'basic_info' => [
            ['type' => 'client_details', 'data' => ['client_name' => 'Harbour Hotels']],
            ['type' => 'contract_dates', 'data' => ['starts_on' => '2027-01-01', 'ends_on' => '2028-12-31']],
        ],
        'people_accounts' => [
            ['type' => 'staff_details', 'data' => ['departments' => ['Kitchen'], 'job_titles' => [], 'employment_types' => []]],
            ['type' => 'branches', 'data' => ['label' => 'Branch']],
        ],
        'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE]]]],
        'products_prices' => [['type' => 'products', 'data' => ['price_display' => 'show']]],
        'ordering' => [['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]]],
        'payments' => [['type' => 'who_pays', 'data' => ['payer_model' => 'allowance', 'card_extras_allowed' => true]]],
        'delivery' => [['type' => 'delivery', 'data' => ['destinations' => ['branch'], 'default_destination' => 'branch']]],
        'returns' => [['type' => 'returns', 'data' => ['return_days' => 30, 'reasons' => ['Wrong size']]]],
        'invoices' => [['type' => 'invoice_schedule', 'data' => ['billing_cycle_days' => 30, 'recipient_name' => 'Accounts', 'recipient_email' => 'ap@example.com', 'payment_terms_days' => 14]]],
        ...$overrides,
    ];
}

/** Staff who may see, change and publish contracts. */
function builderStaff(array $extra = []): Staff
{
    return staffWith(['ViewAny:Contract', 'Update:Contract', 'Publish:Contract', 'ViewAny:ContractVersion', ...$extra]);
}

/**
 * Saves a part of the current contract as the given staff member, signed in just for the call.
 *
 * @param  array<mixed>  $blocks
 */
function saveBuilderPart(string $part, array $blocks, Staff $by, ?string $loaded = null): ContractPart
{
    return asStaff($by, fn () => app(ContractParts::class)->save(
        ContractPartName::from($part), $blocks, $by, $loaded ?? app(ContractParts::class)->token(ContractPartName::from($part)),
    ));
}

/** Fills every part of the current contract, as the given staff member. */
function completeContract(Staff $by, array $overrides = []): void
{
    foreach (builderBlocks($overrides) as $part => $blocks) {
        saveBuilderPart($part, $blocks, $by);
    }
}

/** Task 14: a contract (with its client people, as clientWorld() builds them) that has a published version, so orders can be pinned in it. */
function contractWithVersion(): Contract
{
    $world = clientWorld();
    publishVersion(orderParts());

    return $world['contract'];
}
