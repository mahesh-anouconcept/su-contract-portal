<?php

namespace App\ContractEngine;

use App\Auth\ClientInvitations;
use App\Enums\ContractPartName;
use App\Lunar\Models\ContractProduct;
use App\Models\Account;
use App\Models\Contract;
use App\Models\ContractPart;
use App\Models\ContractVersion;
use App\Models\Membership;
use App\Models\UserInvitation;
use App\Support\ContractContext;

/**
 * Where a contract's guided set-up stands, counted from what really exists in the contract in
 * context (never from a saved flag): the six steps, the checklist, the pre-publish problems and
 * the invitations waiting for the publish. Read-only; the caller has checked the person may see
 * the contract.
 */
final class SetupOverview
{
    public const STEPS = [
        'client' => 'Client',
        'people' => 'People',
        'catalogue' => 'Catalogue',
        'rules' => 'Rules',
        'branding' => 'Branding',
        'publish' => 'Publish',
    ];

    /** Short task names for the checklist; the long reason is the row's hint. */
    private const TASKS = [
        'basic_info' => 'Client name, ABN and contact',
        'people_accounts' => 'What we collect about people',
        'client_access' => 'What clients can do',
        'products_prices' => 'Products and prices',
        'ordering' => 'Who can order and approvals',
        'payments' => 'Who pays',
        'delivery' => 'Delivery',
        'returns' => 'Returns',
        'invoices' => 'Invoices',
    ];

    public function __construct(private readonly ContractContext $context, private readonly ContractPublisher $publisher) {}

    /**
     * @return array{
     *     steps: array<string, array{label: string, state: string, status: string}>,
     *     groups: list<array{title: string, rows: list<array{label: string, hint?: string|null, done: bool, required: bool, step: string, action: string|null}>}>,
     *     problems: list<array{label: string, step: string}>,
     *     done: int, total: int, percent: int,
     *     held: list<array{membership: int, name: string, role: string, account: string, initials: string}>,
     *     published: bool
     * }
     */
    public function read(): array
    {
        $contract = $this->context->contract();
        $missing = $this->publisher->missing();
        $parts = ContractPart::query()->get()->keyBy(fn (ContractPart $part): string => $part->part->value);

        $clientDone = ! isset($missing[ContractPartName::BasicInfo->value]) && trim((string) $contract->client_name) !== '';
        $heads = Account::query()->whereNull('parent_id')->count();
        $branches = Account::query()->whereNotNull('parent_id')->count();
        $admin = Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->exists();
        $products = ContractProduct::query()->count();
        $branding = $contract->brand_logo_path !== null || $contract->brand_primary !== null || $contract->brand_name !== null;
        $published = ContractVersion::query()->exists();
        $rulesDone = $missing === [] || array_keys($missing) === [ContractPartName::BasicInfo->value];
        $rulesMissing = array_diff_key($missing, [ContractPartName::BasicInfo->value => true]);

        $rows = fn (array $names): array => array_map(
            fn (ContractPartName $part): array => ['label' => self::TASKS[$part->value], 'hint' => isset($missing[$part->value]) ? $missing[$part->value][0] : null, 'done' => ! isset($missing[$part->value]), 'required' => true, 'step' => 'rules', 'action' => isset($missing[$part->value]) ? 'Fix' : null],
            $names,
        );

        $groups = [
            ['title' => 'Client and dates', 'rows' => $rows([ContractPartName::BasicInfo])],
            ['title' => 'Accounts and people', 'rows' => [
                ['label' => $heads + $branches > 0 ? 'Head office'.($branches > 0 ? " and {$branches} ".($branches === 1 ? 'branch' : 'branches') : '') : 'No accounts yet', 'done' => $heads > 0, 'required' => true, 'step' => 'people', 'action' => $heads > 0 ? null : 'Add'],
                ['label' => $admin ? 'Main admin chosen'.($this->heldCount() > 0 ? ' (invite sends on publish)' : '') : 'Choose the main admin', 'done' => $admin, 'required' => true, 'step' => 'people', 'action' => $admin ? null : 'Add'],
            ]],
            ['title' => 'Catalogue and prices', 'rows' => [
                ['label' => $products > 0 ? number_format($products).' '.($products === 1 ? 'product' : 'products').' in this contract' : 'Add products to this contract', 'done' => $products > 0, 'required' => true, 'step' => 'catalogue', 'action' => $products > 0 ? null : 'Add products'],
            ]],
            ['title' => 'Contract rules', 'rows' => $rows(array_values(array_filter(ContractPartName::cases(), fn (ContractPartName $part): bool => $part !== ContractPartName::BasicInfo)))],
            ['title' => 'Branding', 'rows' => [
                ['label' => 'Logo, colour and sign-in page', 'done' => $branding, 'required' => true, 'step' => 'branding', 'action' => $branding ? null : 'Fix'],
            ]],
        ];

        $problems = [];

        foreach ($groups as $group) {
            foreach ($group['rows'] as $row) {
                if (! $row['done']) {
                    $problems[] = ['label' => $row['label'], 'step' => $row['step']];
                }
            }
        }

        $all = array_merge(...array_column($groups, 'rows'));
        $done = count(array_filter($all, fn (array $row): bool => $row['done']));

        $steps = [
            'client' => $this->step('Client', $clientDone, $clientDone ? 'Done' : 'Not started'),
            'people' => $this->step('People', $heads > 0 && $admin, $admin ? 'Done' : ($branches > 0 ? 'In progress' : 'Not started')),
            'catalogue' => $this->step('Catalogue', $products > 0, $products > 0 ? 'Done' : 'Not started'),
            'rules' => $this->step('Rules', $rulesDone, $rulesDone ? 'Done' : (count($rulesMissing) < count(ContractPartName::cases()) - 1 ? 'In progress' : 'Not started')),
            'branding' => $this->step('Branding', $branding, $branding ? 'Done' : 'Not started'),
            'publish' => $this->step('Publish', $published, $published ? 'Published' : ($problems === [] ? 'Ready' : 'Not started')),
        ];

        $current = collect($steps)->first(fn (array $step): bool => $step['state'] !== 'done');

        foreach ($steps as $key => $step) {
            if ($current !== null && $step === $current) {
                $steps[$key]['state'] = 'current';
                break;
            }
        }

        return [
            'steps' => $steps,
            'groups' => $groups,
            'problems' => $problems,
            'done' => $done,
            'total' => count($all),
            'percent' => (int) floor($done * 100 / max(1, count($all))),
            'held' => $this->held(),
            'published' => $published,
        ];
    }

    /** @return array{label: string, state: string, status: string} */
    private function step(string $label, bool $done, string $status): array
    {
        return ['label' => $label, 'state' => $done ? 'done' : 'todo', 'status' => $status];
    }

    private function heldCount(): int
    {
        return UserInvitation::query()->held()->count();
    }

    /** @return list<array{membership: int, name: string, role: string, account: string, initials: string}> */
    private function held(): array
    {
        $ids = UserInvitation::query()->held()->pluck('membership_id');

        return Membership::query()->with(['user', 'account', 'role'])->whereIn('id', $ids)->get()->map(function (Membership $membership): array {
            $name = (string) $membership->user?->name;

            return [
                'membership' => (int) $membership->getKey(),
                'name' => $name,
                'role' => $membership->is_main_admin ? 'Main admin' : (string) $membership->role?->name,
                'account' => (string) $membership->account?->name,
                'initials' => collect(preg_split('/\s+/', trim($name)) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode(''),
            ];
        })->all();
    }

    /** Whether new invitations are held right now (no published version). */
    public function holds(): bool
    {
        return app(ClientInvitations::class)->holdsInvitations();
    }

    public function contract(): Contract
    {
        return $this->context->contract();
    }
}
