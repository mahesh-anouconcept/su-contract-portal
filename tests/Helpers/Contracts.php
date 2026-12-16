<?php

use App\Auth\ClientPermissions as P;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Filament\Staff\Pages\NewContract;
use App\Lunar\Models\ContractProduct;
use App\Models\Account;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Support\ContractContext;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;

/** Creates a draft on the New contract page, as a staff member would, and returns the page for further assertions. */
function newContract(string $label, string $legal, string $mode = 'defaults', ?int $source = null): Testable
{
    return Livewire::test(NewContract::class)->set('clientName', $legal)->set('label', $label)->set('mode', $mode)->set('sourceId', $source)->call('create');
}

/**
 * Client details a contract can publish with: a legal name and the main contact the publish needs.
 *
 * @return array<string, string>
 */
function clientDetails(string $name): array
{
    return ['client_name' => $name, 'abn' => '51 824 753 556', 'contact_name' => 'Pat Contact', 'contact_email' => 'pat@client.example'];
}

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
        $parts['ordering'] = [
            ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
            ['type' => 'approval', 'data' => ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'su', 'expiry_days' => 14]],
            ['type' => 'custom_fields', 'data' => ['fields' => $fields]],
        ];
    }

    return $parts;
}

/** The key the builder gave a custom field, found by the name passed to orderField(), in the live version. */
function fieldKey(string $name): string
{
    $label = ucfirst(str_replace('_', ' ', $name));
    $fields = ContractSnapshot::customFields(app(ContractVersions::class)->live()->snapshot);

    return collect($fields)->firstWhere('label', $label)['key'] ?? throw new RuntimeException("No custom field “{$label}” in the live version.");
}

/** A checkout field filled in by the person ordering. */
function orderField(string $key, string $type = 'text', bool $required = false, array $extra = []): array
{
    return ['key' => $key, 'label' => ucfirst(str_replace('_', ' ', $key)), 'type' => $type, 'filled_by' => 'orderer', 'shows_on' => ['order_form', 'invoice'], 'required' => $required, ...$extra];
}

/**
 * Publishes the current contract the way the builder does: every part is saved through
 * ContractParts::save, then ContractPublisher::publish checks and freezes them. There is no other way
 * to make a version in tests, so a test can never hold a version the builder could not write.
 *
 * $parts are blocks by part name. A part you give replaces the builder defaults for that part, and it
 * must hold every block the builder requires (who can order, approval, who pays, and so on): one that
 * lacks a required block makes this throw, unless $withDefaults is true, which adds the missing required
 * blocks from builderBlocks(). A part you leave out takes the defaults of builderBlocks(). A delivery block without a
 * default_destination gets its first destination. $windows set the time-window fields of the blocks
 * that hold them (`order_edit_hours`, `return_days`, `approval_expiry_days`, `cover_days`).
 *
 * @param  array<string, mixed>|null  $parts
 * @param  array<string, int>  $windows
 */
function publishContractVersion(?array $parts = null, array $windows = [], ?string $on = null, AllowanceMode $mode = AllowanceMode::NextReset, ?Staff $by = null, bool $withDefaults = false): ContractVersion
{
    $by ??= builderStaff();
    ensurePublishable();
    $registry = app(BlockRegistry::class);
    $contract = Contract::query()->findOrFail(app(ContractContext::class)->id());
    $defaults = builderBlocks(['basic_info' => [
        ['type' => 'client_details', 'data' => clientDetails($contract->client_name ?: $contract->name)],
        ['type' => 'contract_dates', 'data' => ['ends_on' => null]],
    ]]);
    $given = $parts ?? contractParts();
    $blocksByPart = [];

    foreach ($defaults as $part => $defaultBlocks) {
        $blocks = $given[$part] ?? null;

        if ($blocks === null) {
            $blocksByPart[$part] = $defaultBlocks;

            continue;
        }

        $present = array_column($blocks, 'type');

        foreach ($defaultBlocks as $block) {
            if (! in_array($block['type'], $present, true) && $registry->find(ContractPartName::from($part), $block['type'])->required()) {
                if (! $withDefaults) {
                    throw new InvalidArgumentException("publishContractVersion(): the “{$part}” part has no required “{$block['type']}” block. Give it, or pass withDefaults: true.");
                }

                $blocks[] = $block;
            }
        }

        $blocksByPart[$part] = $blocks;
    }

    foreach (['order_edit_hours' => ['ordering', 'who_can_order'], 'return_days' => ['returns', 'returns'], 'approval_expiry_days' => ['ordering', 'approval']] as $window => [$part, $type]) {
        if (isset($windows[$window])) {
            $key = $window === 'approval_expiry_days' ? 'expiry_days' : $window;
            $blocksByPart[$part] = array_map(fn (array $block): array => $block['type'] === $type ? [...$block, 'data' => [...$block['data'], $key => $windows[$window]]] : $block, $blocksByPart[$part]);
        }
    }

    if (isset($windows['cover_days'])) {
        $blocksByPart['ordering'][] = ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'retroactive_policy' => 'forward_only', 'cover_days' => $windows['cover_days']]];
    }

    foreach ($blocksByPart as $part => $blocks) {
        $blocksByPart[$part] = array_map(function (array $block): array {
            if ($block['type'] === 'custom_fields') {
                // The builder gives each field its own key, so a key a test names is not kept. fieldKey() reads it back.
                $block['data']['fields'] = array_map(fn (array $field): array => array_diff_key($field, ['key' => true]), $block['data']['fields']);
            }

            if ($block['type'] === 'delivery' && ! isset($block['data']['default_destination']) && ($block['data']['destinations'] ?? []) !== []) {
                $block['data']['default_destination'] = $block['data']['destinations'][0];
            }

            return $block;
        }, $blocks);
        saveBuilderPart($part, $blocksByPart[$part], $by);
    }

    return asStaff($by, fn () => app(ContractPublisher::class)->publish(
        $on ?? now('Australia/Sydney')->toDateString(), $mode, $by, app(ContractParts::class)->stateToken(),
    ));
}

/**
 * The first publish of a contract needs a product and a main admin (Task G2). Adds the cheapest ones
 * the current contract lacks, so a test that is not about the gate can still publish.
 */
function ensurePublishable(): void
{
    if (ContractVersion::query()->exists()) {
        return;
    }

    if (! ContractProduct::query()->exists()) {
        contractProduct();
    }

    if (! Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->exists()) {
        clientMember(Account::query()->whereNull('parent_id')->first() ?? Account::factory()->create(['name' => 'Head office']), null, mainAdmin: true);
    }
}

/**
 * Publishes the first version, then deactivates the main admin the publish needed (G2), for a test about
 * a live contract that has no main admin.
 */
function publishWithoutMainAdmin(): ContractVersion
{
    $version = publishContractVersion();
    Membership::query()->where('is_main_admin', true)->get()->each(fn (Membership $admin) => $admin->forceFill(['deactivated_at' => now()])->save());

    return $version;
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

    if ($permissions === null || $permissions === [] || array_diff($permissions, P::all()) !== []) {
        // The builder refuses a contract with no ceiling, or one naming a permission it does not know. Only a
        // version frozen below the builder holds those, and the engine must still treat them safely.
        $parts['client_access'] = $permissions === null ? [] : [['type' => 'access_ceiling', 'data' => ['permissions' => $permissions]]];
        $parts = array_filter($parts);

        return inContract($contract, fn () => publishSnapshotDirect($parts));
    }

    $parts['client_access'] = [['type' => 'access_ceiling', 'data' => ['permissions' => $permissions]]];

    return inContract($contract, fn () => publishContractVersion($parts));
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
            ['type' => 'client_details', 'data' => clientDetails('Harbour Hotels')],
            ['type' => 'contract_dates', 'data' => ['ends_on' => '2028-12-31']],
        ],
        'people_accounts' => [
            ['type' => 'staff_details', 'data' => ['departments' => ['Kitchen'], 'job_titles' => [], 'employment_types' => []]],
            ['type' => 'branches', 'data' => ['label' => 'Branch']],
        ],
        'client_access' => [['type' => 'access_ceiling', 'data' => ['permissions' => [P::ORDER_OWN, P::VIEW_PEOPLE]]]],
        'products_prices' => [['type' => 'products', 'data' => ['price_display' => 'show']]],
        'ordering' => [
            ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
            ['type' => 'approval', 'data' => ['mode' => 'over_allocation_only', 'over_allocation_approver' => 'su', 'expiry_days' => 14]],
        ],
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

/**
 * Saves one block of a part of the current contract the way the editor's autosave does, as the given staff member.
 *
 * @param  array<string, mixed>  $data
 * @return array{key: string, token: string, data: array<string, mixed>}
 */
function saveBuilderBlock(string $part, ?string $key, string $type, array $data, Staff $by, ?string $loaded = null): array
{
    $name = ContractPartName::from($part);
    $contract = Contract::query()->findOrFail(app(ContractContext::class)->id());

    return asStaff($by, fn () => app(ContractParts::class)->saveBlock($contract, $name, $key, $type, $data, $by, $loaded ?? app(ContractParts::class)->blockToken($name, $key, $type)));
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
    publishContractVersion(orderRuleParts());

    return $world['contract'];
}

/**
 * Basic info with a client details block (and a help contact block when given), for a publish.
 *
 * @param  array<string, mixed>  $details
 * @param  array<string, mixed>  $help
 * @return array<string, mixed>
 */
function identityParts(array $details, array $help = []): array
{
    return ['basic_info' => [
        ['type' => 'client_details', 'data' => $details],
        ['type' => 'contract_dates', 'data' => ['ends_on' => null]],
        ...($help === [] ? [] : [['type' => 'help_contact', 'data' => $help]]),
    ]];
}

/**
 * Publishes a version for a contract whose Client details name it (and carry a help contact when given), so clients see that name.
 *
 * @param  array<string, mixed>  $help
 */
function publishClientIdentity(Contract $contract, string $name, array $help = []): void
{
    inContract($contract, fn () => publishContractVersion(identityParts(clientDetails($name), $help)));
}
