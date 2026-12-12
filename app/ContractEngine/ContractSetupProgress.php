<?php

namespace App\ContractEngine;

use App\Lunar\Models\ContractProduct;
use App\Models\Account;
use App\Models\Contract;
use App\Models\Membership;
use App\Support\ContractContext;

/**
 * How far a contract's set-up has got, counted from what really exists in it (never from a saved
 * flag): the client named, a main admin, a delivery address, products in the catalogue, every
 * required part of the rules filled in, branding, and a live version. It reads the contract in the
 * context, with the ordinary scope; the caller has already checked that the person may see it.
 */
final class ContractSetupProgress
{
    public function __construct(
        private readonly ContractContext $context,
        private readonly ContractPublisher $publisher,
        private readonly ContractVersions $versions,
    ) {}

    /**
     * @return array{steps: list<array{key: string, label: string, done: bool, detail: string, tab: string}>, done: int, total: int, percent: int}
     */
    public function forCurrentContract(): array
    {
        $contract = $this->context->contract();
        $missing = $this->publisher->missing();

        $steps = [
            $this->step('client', 'Name the client', $contract->client_name !== null && trim($contract->client_name) !== '', 'Set in the Client details block of the rules.', 'rules'),
            $this->step('main_admin', 'Invite the main admin', Membership::query()->where('is_main_admin', true)->whereNull('deactivated_at')->exists(), 'The person who then invites everyone else.', 'people'),
            $this->step('address', 'Add a delivery address', Account::query()->whereNotNull('address_line_one')->exists(), 'At least one account needs an address to deliver to.', 'addresses'),
            $this->step('catalogue', 'Choose the products', ContractProduct::query()->exists(), 'Add products and set contract prices.', 'catalogue'),
            $this->step('rules', 'Fill in the rules', $missing === [], $missing === [] ? 'Every required part is filled in.' : count($missing).' part(s) still need attention.', 'rules'),
            $this->step('branding', 'Set the branding', $this->hasBranding($contract), 'Logo, colours and help contact for the portal.', 'branding'),
            $this->step('published', 'Publish a version', $this->versions->live() !== null, 'Nobody can order until a version is live.', 'history'),
        ];

        $done = count(array_filter($steps, fn (array $step): bool => $step['done']));

        return ['steps' => $steps, 'done' => $done, 'total' => count($steps), 'percent' => (int) floor($done * 100 / count($steps))];
    }

    /** @return array{key: string, label: string, done: bool, detail: string, tab: string} */
    private function step(string $key, string $label, bool $done, string $detail, string $tab): array
    {
        return ['key' => $key, 'label' => $label, 'done' => $done, 'detail' => $detail, 'tab' => $tab];
    }

    private function hasBranding(Contract $contract): bool
    {
        return $contract->brand_logo_path !== null || $contract->brand_primary !== null || $contract->brand_name !== null;
    }
}
