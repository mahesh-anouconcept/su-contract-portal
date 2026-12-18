<?php

use App\Auth\ClientPermissions as P;
use App\ContractEngine\Blocks\BlockRegistry;
use App\ContractEngine\ContractLifecycle;
use App\ContractEngine\ContractParts;
use App\ContractEngine\ContractPublisher;
use App\ContractEngine\ContractRulesRefused;
use App\ContractEngine\ContractSnapshot;
use App\ContractEngine\ContractVersions;
use App\ContractEngine\Guided\SetupChoices;
use App\ContractEngine\NewContract;
use App\Enums\AllowanceMode;
use App\Enums\ContractPartName;
use App\Enums\ContractStatus;
use App\Filament\Staff\Pages\NewContractAssistant;
use App\Lunar\Models\ContractProduct;
use App\Models\Account;
use App\Models\AllowanceRule;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Support\ContractContext;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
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
        $parts['ordering'] = [
            ['type' => 'who_can_order', 'data' => ['who_orders' => 'both', 'order_edit_hours' => 24]],
            ['type' => 'approval', 'data' => ['mode' => 'none', 'expiry_days' => 14]],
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
 * $legacy is for a test that deliberately checks an older stored version, one the publisher now refuses (for example, the company pays up to a
 * limit and every order needs approval). Such a version is frozen below the publisher. Without it, a refused combination throws, and with it a
 * current combination throws too, so every test that can use the real publisher does.
 *
 * @param  array<string, mixed>|null  $parts
 * @param  array<string, int>  $windows
 */
function publishContractVersion(?array $parts = null, array $windows = [], ?string $on = null, AllowanceMode $mode = AllowanceMode::NextReset, ?Staff $by = null, bool $withDefaults = false, bool $legacy = false): ContractVersion
{
    $by ??= builderStaff();
    ensurePublishable();
    $registry = app(BlockRegistry::class);
    $contract = Contract::query()->findOrFail(app(ContractContext::class)->id());
    $defaults = builderBlocks(['basic_info' => [
        ['type' => 'client_details', 'data' => ['client_name' => $contract->client_name ?: $contract->name]],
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

    // "The company pays up to a limit" is only publishable with a limit set (go live refuses it otherwise). A test that is not about the
    // limit gets one for the moment of publishing: the Allowance block, and a one-item rule in a group that is removed as soon as the
    // version is frozen. A contract that already has a limit keeps it.
    $limitFor = null;

    if ((collect($blocksByPart['payments'] ?? [])->firstWhere('type', 'who_pays')['data']['payer_model'] ?? null) === 'allowance') {
        if (! collect($blocksByPart['ordering'])->contains('type', 'allowance')) {
            $blocksByPart['ordering'][] = ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => $windows['cover_days'] ?? 60]];
        }

        if (! AllowanceRule::query()->where(fn ($rule) => $rule->where('quantity', '>', 0)->orWhere('amount_cents', '>', 0))->exists()) {
            $limitFor = allowanceGroup('Limit while publishing', [], [['kind' => 'replacement', 'quantity' => 1]]);
        }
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

    // A combination the publisher now refuses (SetupChoices::problems, the same list it uses) can still be a frozen version: contracts published
    // before the refusal exist, and the engine must run them. Those, and only those, are frozen below the publisher, like setCeiling() does for a
    // ceiling the builder refuses. Every current combination goes through the real publisher.
    $argLegacy = $legacy;
    $legacy = [];

    foreach ($blocksByPart as $blocks) {
        foreach ($blocks as $block) {
            $legacy[$block['type']] ??= $block['data'];
        }
    }

    $isLegacy = SetupChoices::problems($legacy, true) !== [];

    if ($isLegacy && ! $argLegacy) {
        throw new InvalidArgumentException('publishContractVersion(): this combination of who pays and approval is one the publisher refuses ('.json_encode(SetupChoices::problems($legacy, true)).'). Use a current combination, or pass legacy: true in a test that deliberately checks an older stored version.');
    }

    if ($argLegacy && ! $isLegacy) {
        throw new InvalidArgumentException('publishContractVersion(): legacy: true was passed, but this is a current combination. Drop legacy: true so it goes through the real publisher.');
    }

    if ($isLegacy) {
        // The publisher's own readiness checks run first, as in a real publish.
        $publisher = app(ContractPublisher::class);

        if ($publisher->missing() !== []) {
            throw new ContractRulesRefused('The contract isn’t ready: finish every part first.');
        }

        if (($blockers = $publisher->blockers()) !== []) {
            throw new ContractRulesRefused('The contract can’t go live yet. '.implode(' ', $blockers));
        }

        // The same per-block validation the publisher runs first (a setting a block does not allow is refused whatever the combination).
        foreach ($blocksByPart as $name => $blocks) {
            foreach ($blocks as $index => $block) {
                $definition = $registry->find(ContractPartName::from($name), $block['type']);

                try {
                    $blocksByPart[$name][$index]['data'] = $definition->validate($block['data']);
                } catch (ValidationException $e) {
                    throw new ContractRulesRefused("The “{$definition->label()}” block has a setting that isn’t allowed: ".(collect($e->errors())->flatten()->first() ?? 'check it again.'));
                }
            }
        }

        $contract = Contract::query()->findOrFail(app(ContractContext::class)->id());
        $version = asStaff($by, fn () => app(ContractVersions::class)->publish(ContractPublisher::withWhoOrdersFromPeopleAndPlaces($blocksByPart), array_filter([
            'order_edit_hours' => $legacy['who_can_order']['order_edit_hours'] ?? null,
            'return_days' => $legacy['returns']['return_days'] ?? null,
            'approval_expiry_days' => $legacy['approval']['expiry_days'] ?? null,
            'cover_days' => $legacy['allowance']['cover_days'] ?? null,
        ], fn (?int $days): bool => $days !== null), $on ?? now('Australia/Sydney')->toDateString(), $mode, $by));
        $contract->status === ContractStatus::Draft && $contract->forceFill(['status' => ContractStatus::Live]);
        app(ContractLifecycle::class)->apply($contract);
        $contract->save();
        $limitFor?->rules()->get()->each(fn (AllowanceRule $rule) => $rule->delete());
        $limitFor?->delete();

        return $version;
    }

    try {
        return asStaff($by, fn () => app(ContractPublisher::class)->publish(
            $on ?? now('Australia/Sydney')->toDateString(), $mode, $by, app(ContractParts::class)->stateToken(),
        ));
    } finally {
        if ($limitFor !== null) {
            $limitFor->rules()->get()->each(fn (AllowanceRule $rule) => $rule->delete());
            $limitFor->delete();
        }
    }
}

/**
 * Publishes what the contract's parts hold now, through the real publisher, for a test that saved its parts itself. "The company pays up to
 * a limit" needs a limit to go live, so a test that is not about the limit gets one for the moment of publishing (see publishContractVersion()).
 */
function publishStoredParts(Staff $by, ?string $on = null, AllowanceMode $mode = AllowanceMode::NextReset): ContractVersion
{
    $parts = app(ContractParts::class);
    $payer = collect($parts->all()['payments']->blocks ?? [])->firstWhere('type', 'who_pays')['data']['payer_model'] ?? null;
    $limitFor = null;

    if ($payer === 'allowance') {
        $ordering = $parts->all()['ordering']->blocks ?? [];

        if (! collect($ordering)->contains('type', 'allowance')) {
            $ordering[] = ['type' => 'allowance', 'data' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60]];
            saveBuilderPart('ordering', $ordering, $by);
        }

        if (! AllowanceRule::query()->where(fn ($rule) => $rule->where('quantity', '>', 0)->orWhere('amount_cents', '>', 0))->exists()) {
            $limitFor = allowanceGroup('Limit while publishing', [], [['kind' => 'replacement', 'quantity' => 1]]);
        }
    }

    try {
        return asStaff($by, fn () => app(ContractPublisher::class)->publish($on ?? now('Australia/Sydney')->toDateString(), $mode, $by, $parts->stateToken()));
    } finally {
        $limitFor?->rules()->get()->each(fn (AllowanceRule $rule) => $rule->delete());
        $limitFor?->delete();
    }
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
            ['type' => 'client_details', 'data' => ['client_name' => 'Harbour Hotels']],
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
            ['type' => 'approval', 'data' => ['mode' => 'none', 'expiry_days' => 14]],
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

/** Fills every part of the current contract, as the given staff member. A test about the limit itself passes $withLimit false. */
function completeContract(Staff $by, array $overrides = [], bool $withLimit = true): void
{
    $blocks = builderBlocks($overrides);

    foreach ($blocks as $part => $partBlocks) {
        saveBuilderPart($part, $partBlocks, $by);
    }

    // "The company pays up to a limit" needs a limit to go live, so a contract filled in for a test that is not about the limit gets a small one.
    if ($withLimit && (collect($blocks['payments'])->firstWhere('type', 'who_pays')['data']['payer_model'] ?? null) === 'allowance'
        && ! AllowanceRule::query()->where(fn ($rule) => $rule->where('quantity', '>', 0)->orWhere('amount_cents', '>', 0))->exists()) {
        allowanceGroup('Tops', [], [['kind' => 'replacement', 'quantity' => 2]]);
    }
}

/** Task 14: a contract (with its client people, as clientWorld() builds them) that has a published version, so orders can be pinned in it. */
function contractWithVersion(): Contract
{
    $world = clientWorld();
    publishContractVersion(orderRuleParts(['payer_model' => 'employer', 'card_extras_allowed' => false])); // the company pays everything, Southern Uniforms approves every order

    return $world['contract'];
}

/** Starts a contract blank on the New contract screen, the way a person does, and returns the screen. */
/** A contract made the usual way: it starts with the field groups every contract needs (unlike one started blank). */
function newStartedContract(string $name): Contract
{
    return app(NewContract::class)->create($name, auth('staff')->user());
}

function newBlankContract(string $name): Testable
{
    return Livewire::test(NewContractAssistant::class)->call('chooseStart', 'blank')->set('blankName', $name)->call('createBlank');
}
