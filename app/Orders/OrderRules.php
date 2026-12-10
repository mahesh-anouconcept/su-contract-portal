<?php

namespace App\Orders;

use App\ContractEngine\ContractRulesRefused;
use App\Enums\ApprovalMode;
use App\Models\ContractVersion;
use App\Models\Membership;

/**
 * What a contract version says about who pays and who approves, read from two blocks of its
 * frozen snapshot (task 8's builder will write them; until then a version is published with them
 * by hand):
 *
 * - `who_pays`: `{card_extras: bool, employer_pays_all: bool}`. Missing means false and false.
 * - `approvals`: `{mode, over_allocation_approver: su|client_admin, people: [{membership_id, mode}],
 *   rules: [{mode, department?, employment_type?, job_role?, account_id?}]}`. Missing means every
 *   order needs Southern Uniforms approval (deny by default).
 *
 * A value that isn't one of the known ones is refused, never guessed. Orders read their own
 * pinned version through OrderDetail, so a later version never changes an order in flight.
 */
final class OrderRules
{
    public const WHO_PAYS_BLOCK = 'who_pays';

    public const APPROVALS_BLOCK = 'approvals';

    private const RULE_DIMENSIONS = ['department', 'employment_type', 'job_role', 'account_id'];

    /** @return array{card_extras: bool, employer_pays_all: bool} */
    public static function whoPays(ContractVersion $version): array
    {
        $data = self::block($version, self::WHO_PAYS_BLOCK);

        return [
            'card_extras' => filter_var($data['card_extras'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'employer_pays_all' => filter_var($data['employer_pays_all'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * The mode for this person's orders: a setting for the person first, then the most specific
     * matching rule (a tie goes to the stricter mode), then the contract default.
     */
    public static function approvalMode(ContractVersion $version, Membership $buyer): ApprovalMode
    {
        $data = self::block($version, self::APPROVALS_BLOCK);

        if ($data === []) {
            return ApprovalMode::Su;
        }

        foreach (self::list($data['people'] ?? []) as $person) {
            if (is_array($person) && (int) ($person['membership_id'] ?? 0) === (int) $buyer->getKey()) {
                return self::mode($person['mode'] ?? null);
            }
        }

        $best = null;
        $bestSpecificity = -1;

        foreach (self::list($data['rules'] ?? []) as $rule) {
            if (! is_array($rule)) {
                throw new ContractRulesRefused('An approval rule in this contract is not set up correctly.');
            }

            $mode = self::mode($rule['mode'] ?? null);
            $specificity = 0;
            $matches = true;

            foreach (self::RULE_DIMENSIONS as $dimension) {
                if (isset($rule[$dimension]) && $rule[$dimension] !== '') {
                    $specificity++;
                    $matches = $matches && (string) $rule[$dimension] === (string) $buyer->getAttribute($dimension);
                }
            }

            if (! $matches) {
                continue;
            }

            if ($best === null || $specificity > $bestSpecificity || ($specificity === $bestSpecificity && $mode->strictness() > $best->strictness())) {
                $best = $mode;
                $bestSpecificity = $specificity;
            }
        }

        return $best ?? self::mode($data['mode'] ?? null);
    }

    /** Who approves an `over_allocation_only` order: Southern Uniforms by default. */
    public static function overAllocationApprover(ContractVersion $version): string
    {
        $approver = self::block($version, self::APPROVALS_BLOCK)['over_allocation_approver'] ?? 'su';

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

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : throw new ContractRulesRefused('An approval setting in this contract is not set up correctly.');
    }
}
