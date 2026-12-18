<?php

namespace App\Orders;

use App\ContractEngine\ContractRulesRefused;
use App\Enums\ApprovalMode;
use App\Enums\WhoOrders;
use App\Models\ContractVersion;

/**
 * What a contract version says about who pays and who approves, read from two blocks of its
 * frozen snapshot, exactly as the contract builder writes them:
 *
 * - `who_pays`: `{payer_model: allowance|employer|person, card_extras_allowed: bool}`. Missing means
 *   nothing beyond an allowance can be bought (deny by default). An unknown model is refused.
 * - `approval`: `{mode: none|su|client_admin|both|over_allocation_only, over_allocation_approver:
 *   su|client_admin, expiry_days}`. Missing means every order needs Southern Uniforms approval
 *   (deny by default). An unknown value is refused, never guessed.
 *
 * Orders read their own pinned version through OrderDetail, so a later version never changes an
 * order in flight.
 */
final class OrderRules
{
    public const WHO_PAYS_BLOCK = 'who_pays';

    public const APPROVAL_BLOCK = 'approval';

    public const WHO_CAN_ORDER_BLOCK = 'who_can_order';

    /**
     * Each builder payer model, as what the engine does with it:
     * - `allowance`: the company pays the allowance; the rest goes on a card only if `card_extras_allowed`.
     * - `employer`: the company pays everything. No card.
     * - `person`: the person pays everything by card. The allowance is not used.
     *
     * @return array{card_extras: bool, employer_pays_all: bool, person_pays_all: bool}
     */
    public static function whoPays(ContractVersion $version): array
    {
        $data = self::block($version, self::WHO_PAYS_BLOCK);

        if ($data === []) {
            return ['card_extras' => false, 'employer_pays_all' => false, 'person_pays_all' => false];
        }

        return match ($data['payer_model'] ?? null) {
            'allowance' => is_bool($data['card_extras_allowed'] ?? null)
                ? ['card_extras' => $data['card_extras_allowed'], 'employer_pays_all' => false, 'person_pays_all' => false]
                : throw new ContractRulesRefused('The card setting in this contract is not set up correctly.'),
            'employer' => ['card_extras' => false, 'employer_pays_all' => true, 'person_pays_all' => false],
            'person' => ['card_extras' => true, 'employer_pays_all' => false, 'person_pays_all' => true],
            default => throw new ContractRulesRefused('The payer setting in this contract is not one the portal knows.'),
        };
    }

    /**
     * Who may order under this version: the `who_can_order` block's `who_orders` (people order for
     * themselves, others = admins order for other people, both). The one source for this rule. A
     * missing block or an unknown value is refused, never guessed.
     */
    public static function whoOrders(ContractVersion $version): WhoOrders
    {
        $value = self::block($version, self::WHO_CAN_ORDER_BLOCK)['who_orders'] ?? null;
        $who = is_string($value) ? WhoOrders::tryFrom($value) : null;

        return in_array($who, [WhoOrders::People, WhoOrders::Others, WhoOrders::Both], true)
            ? $who
            : throw new ContractRulesRefused('Who can order is not set up correctly in this contract.');
    }

    /** Does the person pay for everything by card, with no allowance in use? */
    public static function personPaysEverything(ContractVersion $version): bool
    {
        return (self::block($version, self::WHO_PAYS_BLOCK)['payer_model'] ?? null) === 'person';
    }

    /** The contract's approval mode. No block means Southern Uniforms approves every order. */
    public static function approvalMode(ContractVersion $version): ApprovalMode
    {
        $data = self::block($version, self::APPROVAL_BLOCK);

        return $data === [] ? ApprovalMode::Su : self::mode($data['mode'] ?? null);
    }

    /**
     * Is an order past the allowance? Yes when any product line is not funded by an allowance group:
     * an employer-paid line with no group, or a card line. One meaning for checkout's note and for
     * approval routing. A person-pays contract has no allowance, so every order is past it (deny by
     * default); the publisher refuses that pairing with `over_allocation_only`, so only damaged data gets here.
     *
     * @param  iterable<int|null>  $productLineGroupIds  the allowance group of each product line, null for none
     */
    public static function pastAllowance(ContractVersion $version, iterable $productLineGroupIds): bool
    {
        if ((self::block($version, self::WHO_PAYS_BLOCK)['payer_model'] ?? null) === 'person') {
            return true;
        }

        foreach ($productLineGroupIds as $groupId) {
            if ($groupId === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Who approves an order that goes over the limit, when the contract answers "over the limit" with an approver: the company pays up to
     * the limit, there is no card, and an order past it waits for the named approver (the main admin or Southern Uniforms). Null for every
     * other contract (card extras, refusal, or the company pays everything), where nothing past the limit is ever planned.
     */
    public static function overLimitApprover(ContractVersion $version): ?string
    {
        $pays = self::block($version, self::WHO_PAYS_BLOCK);

        if (($pays['payer_model'] ?? null) !== 'allowance' || ($pays['card_extras_allowed'] ?? null) !== false) {
            return null;
        }

        return self::approvalMode($version) === ApprovalMode::OverAllocationOnly ? self::overAllocationApprover($version) : null;
    }

    /** Who approves an `over_allocation_only` order: Southern Uniforms by default, and always for a person-pays contract. */
    public static function overAllocationApprover(ContractVersion $version): string
    {
        if ((self::block($version, self::WHO_PAYS_BLOCK)['payer_model'] ?? null) === 'person') {
            return 'su';
        }

        $approver = self::block($version, self::APPROVAL_BLOCK)['over_allocation_approver'] ?? 'su';

        return in_array($approver, ['su', 'client_admin'], true) ? $approver : throw new ContractRulesRefused('The approver for over-allowance orders must be Southern Uniforms or the client admin.');
    }

    /** @return array<string, mixed> */
    private static function block(ContractVersion $version, string $type): array
    {
        foreach ($version->snapshot['parts'] ?? [] as $blocks) {
            foreach ($blocks as $block) {
                if ($block['type'] === $type) {
                    return $block['data'];
                }
            }
        }

        return [];
    }

    private static function mode(mixed $value): ApprovalMode
    {
        return is_string($value) ? (ApprovalMode::tryFrom($value) ?? throw new ContractRulesRefused('An approval setting in this contract is not one the portal knows.')) : throw new ContractRulesRefused('An approval setting in this contract is not set up correctly.');
    }
}
