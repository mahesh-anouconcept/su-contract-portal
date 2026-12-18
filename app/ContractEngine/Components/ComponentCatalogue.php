<?php

namespace App\ContractEngine\Components;

use App\ContractEngine\Blocks\AccessCeilingBlock;
use App\ContractEngine\Blocks\BlueprintBlock;
use App\ContractEngine\Blocks\InvoiceScheduleBlock;
use App\ContractEngine\Blocks\StructureLimitsBlock;
use App\ContractEngine\Blocks\WhoPaysBlock;
use App\ContractEngine\Guided\SetupChoices;
use App\Enums\ContractPartName;
use App\Enums\DeliveryDestination;

/**
 * The mapping between a ready-made component on the Blueprint canvas and the engine block that
 * gives it its behaviour. The engine keeps its own rules (the Block classes and services); the
 * catalogue only says which block a card binds to, which of its fields are locked (built in), the
 * defaults, and which lists the card offers as a source for a pick list.
 *
 * It also holds the one guard that decides what the browser may set: a card's `component` and a
 * field's `engine` are set here and never taken from the browser (seal()).
 *
 * @phpstan-type EngineField array{key: string, label: string, type: string, form?: string, optional?: bool, hideable?: bool, unit?: string, choices?: list<string>, sync?: string, list?: bool, reserved?: bool, added_later?: bool, varies_by?: list<string>, links?: list<array{how: string, to: array{component: string, field: string}}>}
 * @phpstan-type Component array{label: string, former?: list<string>, within?: string, retired?: list<string>, stage: string, icon: string, part: ContractPartName, block: string|null, required: bool, placeable: bool, filled_by: string, shows_on: list<string>, fields: list<EngineField>, starter?: list<array{label: string, type: string}>, defaults: array<string, mixed>|null}
 * @phpstan-type Blocks list<array{type: string, key: string|null, data: array<string, mixed>}>
 */
final class ComponentCatalogue
{
    /** The only `vary_by` that is stored without a target: a stored Allowance card whose rules use two dimensions or more. */
    public const SET_IN = 'allowance_setup';

    /** The Allowance rule dimension each pick list can stand for: `component.engine_field` => dimension. */
    public const ALLOWANCE_DIMENSIONS = [
        'staff_details.department' => 'department',
        'staff_details.job_title' => 'job_role',
        'staff_details.employment_type' => 'employment_type',
        'sites.site_name' => 'account_id',
    ];

    /** The stages a contract is read in, in order: key => name. The library groups its components by them; "Shared" is every component a person made. */
    public const STAGES = [
        'client' => 'Client and contract', 'admin' => 'Admin account', 'people' => 'People', 'products' => 'Products and prices',
        'ordering' => 'Ordering rules', 'payment' => 'Payment', 'delivery' => 'Delivery', 'returns' => 'Returns', 'invoicing' => 'Invoicing',
        self::SHARED => 'Shared',
    ];

    public const SHARED = 'shared';

    /** What each ready-made field group is for: the text of its (i) on the Structure tab. */
    private const ABOUT = [
        'client_details' => 'Who the client is and how to reach them.',
        'contract_period' => 'When orders open and the last day of ordering.',
        'main_admin' => 'The person at the client who runs their portal, and what they can do.',
        'account_structure' => 'How the client is organised, who signs in and the limits on branches and users.',
        'staff_details' => 'What is known about each person, such as department or job title.',
        'sites' => 'The branches and sites where people work and orders can go.',
        'allowance' => 'How much each person may order in a period, in items, money or both.',
        'who_pays' => 'Who pays for each order line.',
        'approval' => 'Which orders need approval, and who approves them.',
        'who_can_order' => 'Who may order, and for whom.',
        'delivery' => 'Where orders go and how freight is charged.',
        'returns' => 'When and how items can come back.',
        'invoices' => 'How often invoices go out and to whom.',
        'embroidery' => 'Decoration on garments and who pays for it.',
        'cost_centre' => 'A cost centre for each person or order.',
    ];

    /** What a field group is for, in plain words. */
    public static function about(?string $component): string
    {
        return self::ABOUT[$component ?? ''] ?? 'A field group of your own for this contract.';
    }

    /** @var array<string, Component>|null */
    private static ?array $all = null;

    /** The position of a stage in the contract's reading order (a component with no stage is last). */
    public static function stageRank(?string $stage): int
    {
        $at = array_search($stage, array_keys(self::STAGES), true);

        return $at === false ? count(self::STAGES) - 1 : $at;
    }

    /** The stage of a ready-made component. */
    public static function stageOf(?string $component): string
    {
        return self::find($component)['stage'] ?? self::SHARED;
    }

    /**
     * @return array<string, Component>
     */
    public static function all(): array
    {
        return self::$all ??= self::build();
    }

    /**
     * @return Component|null
     */
    public static function find(?string $component): ?array
    {
        return $component === null ? null : (self::all()[$component] ?? null);
    }

    /** @return list<string> components a card may be */
    public static function placeableKeys(): array
    {
        return array_keys(array_filter(self::all(), fn (array $component): bool => $component['placeable']));
    }

    /** The component a card sits inside (Sites sits inside People and places), or null. */
    public static function within(?string $component): ?string
    {
        return self::find($component)['within'] ?? null;
    }

    /** The component an engine block type belongs to, or null (the block has no card). */
    public static function forBlockType(string $type): ?string
    {
        foreach (self::all() as $key => $component) {
            if ($component['block'] === $type && $component['placeable']) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @return array<string, EngineField> the component's built-in fields, by key (the reserved ones too)
     */
    public static function engineFields(?string $component): array
    {
        return array_column(self::find($component)['fields'] ?? [], null, 'key');
    }

    /**
     * Every link the engine makes between built-in fields, declared once next to the fields (what the engine really does, read from its code):
     * the Relationships list and the field group pages show them as read-only lines ("Built in"). A link only appears in a contract that holds
     * the card. `to` names a component and one of its built-in fields.
     *
     * @return list<array{component: string, field: string, label: string, how: string, to: array{component: string, field: string}}>
     */
    public static function builtInLinks(): array
    {
        $links = [];

        foreach (self::all() as $key => $component) {
            foreach ($component['fields'] as $field) {
                foreach ($field['links'] ?? [] as $link) {
                    $links[] = ['component' => $key, 'field' => $field['key'], 'label' => $field['label'], 'how' => $link['how'], 'to' => $link['to']];
                }
            }
        }

        return $links;
    }

    /**
     * The built-in links of one built-in field, as plain text for a read-only line: "uses the address of the person’s branch or site, from Sites › Address".
     *
     * @return list<string>
     */
    public static function linkSentences(?string $component, ?string $engine): array
    {
        $out = [];

        foreach (self::engineFields($component)[$engine]['links'] ?? [] as $link) {
            $out[] = $link['how'].' '.self::label($link['to']['component'], $link['to']['field']);
        }

        return $out;
    }

    /** "Sites › Address": a component and one of its built-in fields, by name. */
    public static function label(string $component, string $field): string
    {
        return (self::find($component)['label'] ?? $component).' › '.(self::engineFields($component)[$field]['label'] ?? $field);
    }

    /** Is this built-in field a list the card offers as a source for a pick list, and for "different for each"? */
    public static function isList(?string $component, ?string $engine): bool
    {
        return $component !== null && $engine !== null && (self::engineFields($component)[$engine]['list'] ?? false) === true;
    }

    /**
     * May a field take its choices from this field? Any list the contract has: a field of the contract's own that is a pick list, or a
     * built-in field that is a list (sites, levels, departments, job titles, employment types, reasons, cost centres). Engine settings are never offered.
     */
    public static function isPickSource(?string $component, ?string $engine, string $type): bool
    {
        return $engine === null ? $type === 'choice' : (self::dimensionOf($component, $engine) !== null || self::isList($component, $engine));
    }

    /** The rule dimension a pick list stands for in Allowance rules, or null. */
    public static function dimensionOf(?string $component, ?string $engine): ?string
    {
        return self::ALLOWANCE_DIMENSIONS[$component.'.'.$engine] ?? null;
    }

    /**
     * A ready-made card, as the canvas adds it: no keys yet (the save issues them), the built-in fields
     * locked, their choices held by the engine block. The reserved Money field is not stored.
     *
     * @return array{type: string, key: null, data: array<string, mixed>}
     */
    public static function card(string $component): array
    {
        $definition = self::find($component);

        if ($definition === null || ! $definition['placeable']) {
            throw new \InvalidArgumentException("The component {$component} can’t be placed.");
        }

        $fields = [];

        foreach ($definition['fields'] as $field) {
            if (($field['reserved'] ?? false) === true) {
                continue;
            }

            $fields[] = [
                'key' => null, 'label' => $field['label'], 'type' => $field['type'], 'required' => false,
                'filled_by' => $definition['filled_by'], 'shows_on' => $definition['shows_on'], 'choices' => [],
                'engine' => $field['key'],
                ...(isset($field['unit']) ? ['unit' => $field['unit']] : []),
            ];
        }

        // A component with no engine block starts with ordinary fields, which checkout reads like any other.
        foreach ($definition['starter'] ?? [] as $starter) {
            $fields[] = ['key' => null, 'label' => $starter['label'], 'type' => $starter['type'], 'required' => false, 'filled_by' => $definition['filled_by'], 'shows_on' => $definition['shows_on'], 'choices' => []];
        }

        return ['type' => BlueprintBlock::TYPE, 'key' => null, 'data' => ['name' => $definition['label'], 'icon' => $definition['icon'], 'component' => $component, 'fields' => $fields]];
    }

    /**
     * The engine block a new card needs, with data that passes the block's own rules. Null where no valid
     * default exists (Invoices needs a real recipient, so the starter must ask for one).
     *
     * @return array{type: string, key: null, data: array<string, mixed>}|null
     */
    public static function engineBlock(string $component): ?array
    {
        $definition = self::find($component);

        return $definition === null || $definition['block'] === null || $definition['defaults'] === null
            ? null
            : ['type' => $definition['block'], 'key' => null, 'data' => $definition['defaults']];
    }

    /**
     * Sets what the browser may not set. A card's `component` and a field's `engine` come only from what is already
     * stored for that key; a new card may name a placeable component, and then only that component's built-in fields
     * may carry `engine`. Anything else is dropped. `own` is set here too: true for a field added to a ready-made or
     * library card after it was placed, never taken from the browser.
     *
     * @param  mixed  $blocks  the blocks the browser sent for one part
     * @param  Blocks  $stored  the part as stored now
     * @return mixed the same blocks, sealed (anything that is not a list of blueprint blocks is left for the registry to refuse)
     */
    public static function seal(mixed $blocks, array $stored): mixed
    {
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            return $blocks;
        }

        $storedBlocks = [];

        foreach ($stored as $block) {
            $storedBlocks[$block['key']] = $block;
        }

        foreach ($blocks as $index => $block) {
            if (! is_array($block) || ($block['type'] ?? null) !== BlueprintBlock::TYPE || ! is_array($block['data'] ?? null)) {
                continue;
            }

            $key = is_string($block['key'] ?? null) ? $block['key'] : null;
            $before = $key !== null ? ($storedBlocks[$key] ?? null) : null;
            $component = $before !== null ? ($before['data']['component'] ?? null) : self::placeableOrNull($block['data']['component'] ?? null);
            $storedFields = $before === null ? [] : array_column($before['data']['fields'] ?? [], null, 'key');
            // A new card may carry its component's built-in fields. A stored card may only gain one it lacks, which is how a built-in field
            // added to the catalogue later (`added_later`) reaches a card stored before it (RequiredFieldGroups::ensure).
            $builtIn = array_diff_key(self::engineFields($component), array_flip(array_filter(array_column($storedFields, 'engine'), 'is_string')));
            $taken = [];
            $fields = is_array($block['data']['fields'] ?? null) ? $block['data']['fields'] : [];

            foreach ($fields as $row => $field) {
                if (! is_array($field)) {
                    continue;
                }

                $was = is_string($field['key'] ?? null) ? ($storedFields[$field['key']] ?? null) : null;
                $engine = $was !== null ? ($was['engine'] ?? null) : (is_string($field['engine'] ?? null) && isset($builtIn[$field['engine']]) && ! isset($taken[$field['engine']]) ? $field['engine'] : null);

                if ($engine !== null) {
                    $taken[$engine] = true;
                }

                unset($field['engine'], $field['own']);

                if ($engine !== null) {
                    $field['engine'] = $engine;
                }

                if ($was !== null ? ($was['own'] ?? false) === true : ($before !== null && $engine === null && ($component !== null || isset($before['data']['source'])))) {
                    $field['own'] = true;
                }

                $fields[$row] = $field;
            }

            $block['data']['fields'] = $fields;
            unset($block['data']['component']);

            if ($component !== null) {
                $block['data']['component'] = $component;
            }

            $blocks[$index] = $block;
        }

        return $blocks;
    }

    /**
     * Moves the choices of a built-in list into the engine block that holds them, in the same part: a card's Staff
     * details choices are written to the Staff details block, through that block's own rules (the registry checks them).
     * A non-empty `choices` sets the list, an explicit null clears it, and an empty list or none leaves it alone. Either way the
     * card keeps no choices of its own for a built-in field.
     *
     * @param  mixed  $blocks  one part's blocks, already sealed
     */
    public static function sync(mixed $blocks): mixed
    {
        if (! is_array($blocks) || ! array_is_list($blocks)) {
            return $blocks;
        }

        foreach ($blocks as $index => $block) {
            $component = is_array($block) && ($block['type'] ?? null) === BlueprintBlock::TYPE ? ($block['data']['component'] ?? null) : null;
            $definition = is_string($component) ? self::find($component) : null;

            if ($definition === null || ! is_array($block['data']['fields'] ?? null)) {
                continue;
            }

            $built = array_column($definition['fields'], null, 'key');

            foreach ($block['data']['fields'] as $row => $field) {
                $engine = is_array($field) ? ($field['engine'] ?? null) : null;

                if (! is_string($engine) || ! isset($built[$engine])) {
                    continue;
                }

                $given = array_key_exists('choices', $field) ? $field['choices'] : [];

                if (isset($built[$engine]['sync']) && ($given === null || (is_array($given) && $given !== []))) {
                    foreach ($blocks as $at => $other) {
                        if (is_array($other) && ($other['type'] ?? null) === $definition['block'] && is_array($other['data'] ?? null)) {
                            $blocks[$at]['data'][$built[$engine]['sync']] = $given ?? [];
                        }
                    }
                }

                $blocks[$index]['data']['fields'][$row]['choices'] = [];
            }
        }

        return $blocks;
    }

    private static function placeableOrNull(mixed $component): ?string
    {
        return is_string($component) && in_array($component, self::placeableKeys(), true) ? $component : null;
    }

    /**
     * @return array<string, Component>
     */
    private static function build(): array
    {
        $su = 'southern_uniforms';
        $orderForm = ['order_form'];
        $fixed = fn (array $choices): array => array_values($choices);

        return [
            'client_details' => [
                'stage' => 'client', 'label' => 'Client details', 'icon' => 'building', 'part' => ContractPartName::BasicInfo, 'block' => 'client_details', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [
                    ['key' => 'client_name', 'label' => 'Client name', 'type' => 'text'],
                    ['key' => 'contact_name', 'label' => 'Main contact', 'type' => 'text', 'optional' => true],
                    ['key' => 'contact_email', 'label' => 'Contact email', 'type' => 'email', 'optional' => true],
                    ['key' => 'contact_phone', 'label' => 'Contact phone', 'type' => 'phone', 'optional' => true, 'hideable' => true],
                ],
                // No safe default: the block needs the client's name, so it comes from set-up.
                'defaults' => null,
            ],
            'contract_period' => [
                'stage' => 'client', 'label' => 'Contract period', 'icon' => 'document', 'part' => ContractPartName::BasicInfo, 'block' => 'contract_dates', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [['key' => 'ends_on', 'label' => 'Last day of ordering', 'type' => 'date', 'optional' => true]],
                'defaults' => ['ends_on' => null],
            ],
            'main_admin' => [
                'stage' => 'admin', 'label' => 'Main admin', 'icon' => 'shield', 'part' => ContractPartName::ClientAccess, 'block' => 'access_ceiling', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [['key' => 'permissions', 'label' => 'What they can do', 'type' => 'choice', 'choices' => array_values(AccessCeilingBlock::tickable())]],
                // No safe default: the ceiling decides what a client admin can do, so a person ticks it.
                'defaults' => null,
            ],
            // People and places (piece 2): the organisation's shape and who signs in and orders (asked only here). Its Sites card sits inside it (`within`), so the two show
            // as one section on Structure and one step on Details, while each keeps its own stored card and engine block.
            'account_structure' => [
                'stage' => 'people', 'label' => 'People and places', 'former' => ['Account structure'], 'icon' => 'users', 'part' => ContractPartName::PeopleAccounts, 'block' => 'structure_limits', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [
                    ['key' => 'levels', 'label' => 'Levels', 'type' => 'number', 'list' => true, 'links' => [['how' => 'limits how many levels deep', 'to' => ['component' => 'sites', 'field' => 'site_name']]]],
                    ['key' => 'clients_add_branches', 'label' => 'Clients can add branches', 'type' => 'yes_no'],
                    ['key' => 'max_branches', 'label' => 'Most branches', 'type' => 'number', 'optional' => true, 'links' => [['how' => 'limits how many', 'to' => ['component' => 'sites', 'field' => 'site_name']]]],
                    ['key' => 'max_users', 'label' => 'Most users', 'type' => 'number', 'optional' => true],
                    ['key' => 'max_users_per_branch', 'label' => 'Most users per branch', 'type' => 'number', 'optional' => true],
                    ['key' => 'who_orders', 'label' => 'Who signs in and orders', 'type' => 'choice', 'form' => 'who_orders', 'choices' => $fixed(StructureLimitsBlock::WHO_SIGNS_IN), 'added_later' => true],
                ],
                // "Who logs in" was an interim field (17/12/2026, opened on Grace Care) replaced by "Who signs in and orders".
                'retired' => ['who_logs_in'],
                'defaults' => ['levels' => 5, 'level_names' => [], 'clients_add_branches' => true, 'max_branches' => null, 'max_users' => null, 'max_users_per_branch' => null],
            ],
            'staff_details' => [
                'stage' => 'people', 'label' => 'Staff details', 'icon' => 'users', 'part' => ContractPartName::PeopleAccounts, 'block' => 'staff_details', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [
                    ['key' => 'department', 'label' => 'Department', 'type' => 'choice', 'sync' => 'departments', 'list' => true, 'form' => 'departments', 'optional' => true, 'hideable' => true],
                    ['key' => 'job_title', 'label' => 'Job title', 'type' => 'choice', 'sync' => 'job_titles', 'list' => true, 'form' => 'job_titles', 'optional' => true, 'hideable' => true],
                    ['key' => 'employment_type', 'label' => 'Employment type', 'type' => 'choice', 'sync' => 'employment_types', 'list' => true, 'form' => 'employment_types', 'optional' => true, 'hideable' => true],
                ],
                'defaults' => ['departments' => [], 'job_titles' => [], 'employment_types' => []],
            ],
            'sites' => [
                'stage' => 'people', 'label' => 'Sites', 'within' => 'account_structure', 'icon' => 'building', 'part' => ContractPartName::PeopleAccounts, 'block' => 'branches', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [
                    ['key' => 'site_name', 'label' => 'Site name', 'type' => 'text', 'list' => true],
                    ['key' => 'address', 'label' => 'Address', 'type' => 'text'],
                ],
                'defaults' => ['label' => 'Branch'],
            ],
            'allowance' => [
                'stage' => 'ordering', 'label' => 'Allowance', 'icon' => 'star', 'part' => ContractPartName::Ordering, 'block' => 'allowance', 'required' => false, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [
                    ['key' => 'items_per_year', 'label' => 'Items per year', 'type' => 'number', 'varies_by' => array_keys(self::ALLOWANCE_DIMENSIONS), 'links' => [
                        ['how' => 'can be different for each', 'to' => ['component' => 'staff_details', 'field' => 'department']],
                        ['how' => 'can be different for each', 'to' => ['component' => 'staff_details', 'field' => 'job_title']],
                        ['how' => 'can be different for each', 'to' => ['component' => 'staff_details', 'field' => 'employment_type']],
                        ['how' => 'can be different for each', 'to' => ['component' => 'sites', 'field' => 'site_name']],
                    ]],
                    ['key' => 'money_per_year', 'label' => 'Money per year', 'type' => 'number', 'unit' => BlueprintBlock::MONEY_UNIT, 'reserved' => true],
                ],
                'defaults' => ['period_months' => 12, 'reset_basis' => 'anniversary', 'fixed_reset_date' => null, 'cover_days' => 60],
            ],
            'who_pays' => [
                'stage' => 'payment', 'label' => 'Who pays', 'icon' => 'receipt', 'part' => ContractPartName::Payments, 'block' => 'who_pays', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [['key' => 'payer', 'label' => 'Who pays', 'type' => 'choice', 'form' => 'payer_model', 'choices' => $fixed(WhoPaysBlock::MODELS), 'links' => [['how' => 'spends what the company pays against', 'to' => ['component' => 'allowance', 'field' => 'items_per_year']]]]],
                'defaults' => ['payer_model' => 'allowance', 'card_extras_allowed' => true],
            ],
            'approval' => [
                'stage' => 'ordering', 'label' => 'Approval', 'icon' => 'shield', 'part' => ContractPartName::Ordering, 'block' => 'approval', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [['key' => 'approver', 'label' => 'Who approves', 'type' => 'choice', 'form' => 'mode', 'choices' => $fixed(SetupChoices::approvalLabels()), 'links' => [['how' => 'needs the main admin, as set in', 'to' => ['component' => 'main_admin', 'field' => 'permissions']]]]],
                'defaults' => ['mode' => 'su', 'over_allocation_approver' => null, 'expiry_days' => 14],
            ],
            'who_can_order' => [
                'stage' => 'ordering', 'label' => 'Who can order', 'icon' => 'user', 'part' => ContractPartName::Ordering, 'block' => 'who_can_order', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                // Who orders moved to People and places (piece 2): a stored card's old built-in field is taken off when the contract is opened.
                'fields' => [['key' => 'order_edit_hours', 'label' => 'Hours an order can be changed', 'type' => 'number', 'added_later' => true]],
                'retired' => ['who_orders'],
                'defaults' => ['order_edit_hours' => 24],
            ],
            'delivery' => [
                'stage' => 'delivery', 'label' => 'Delivery', 'icon' => 'truck', 'part' => ContractPartName::Delivery, 'block' => 'delivery', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [
                    ['key' => 'deliver_to', 'label' => 'Deliver to', 'type' => 'choice', 'form' => 'destinations', 'choices' => $fixed(DeliveryDestination::options()), 'links' => [['how' => 'uses the address of the person’s branch or site, from', 'to' => ['component' => 'sites', 'field' => 'address']]]],
                    // The charged choices are not offered: the publisher refuses them until checkout can charge freight.
                    ['key' => 'freight', 'label' => 'Freight', 'type' => 'choice', 'choices' => ['Free freight', 'Included in the item price']],
                ],
                'defaults' => ['destinations' => ['branch'], 'default_destination' => 'branch'],
            ],
            'returns' => [
                'stage' => 'returns', 'label' => 'Returns', 'icon' => 'cube', 'part' => ContractPartName::Returns, 'block' => 'returns', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [
                    ['key' => 'return_days', 'label' => 'Days to return', 'type' => 'number'],
                    ['key' => 'reasons', 'label' => 'Reasons', 'type' => 'choice', 'sync' => 'reasons', 'list' => true],
                ],
                'defaults' => ['return_days' => 30, 'reasons' => ['Wrong size', 'Faulty item']],
            ],
            'invoices' => [
                'stage' => 'invoicing', 'label' => 'Invoices', 'icon' => 'document', 'part' => ContractPartName::Invoices, 'block' => 'invoice_schedule', 'required' => true, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm,
                'fields' => [
                    ['key' => 'how_often', 'label' => 'How often', 'type' => 'choice', 'form' => 'billing_cycle_days', 'choices' => $fixed(InvoiceScheduleBlock::CYCLES)],
                    ['key' => 'send_to', 'label' => 'Send to', 'type' => 'text', 'form' => 'recipient_mode', 'links' => [['how' => 'receives the invoices for what the company pays, as set in', 'to' => ['component' => 'who_pays', 'field' => 'payer']]]],
                ],
                // No safe default: the block needs a real recipient, so the starter has to ask for one.
                'defaults' => null,
            ],
            'embroidery' => [
                'stage' => 'products', 'label' => 'Embroidery', 'icon' => 'tag', 'part' => ContractPartName::ProductsPrices, 'block' => 'decoration', 'required' => false, 'placeable' => true,
                'filled_by' => $su, 'shows_on' => $orderForm, 'fields' => [],
                // One logo to start with (the block needs at least one); its products, price and lead time are set up in its Details step.
                'defaults' => ['decorations' => [['key' => null, 'name' => 'Company logo', 'position' => 'left_chest', 'method' => 'embroidery', 'artwork_ref' => null]], 'applies' => [], 'lead_time_days' => 0, 'no_change_of_mind_returns' => true],
            ],
            'cost_centre' => [
                'stage' => 'ordering', 'label' => 'Cost centre', 'icon' => 'tag', 'part' => ContractPartName::Ordering, 'block' => null, 'required' => false, 'placeable' => true,
                'filled_by' => 'orderer', 'shows_on' => $orderForm, 'fields' => [], 'starter' => [['label' => 'Code', 'type' => 'text']], 'defaults' => null,
            ],
        ];
    }
}
