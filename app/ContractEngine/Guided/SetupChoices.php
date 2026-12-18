<?php

namespace App\ContractEngine\Guided;

use App\ContractEngine\Blocks\BlueprintBlock;
use App\Models\ContractPart;

/**
 * The one source of the choices and their words for the set-up questions (plan 1c). The guided assistant (GuidedTree), the Details cards
 * (the blocks), the Structure field choices, the contract summaries and the client screens all read these, so the same idea has the same
 * name and the same choices everywhere. Keys are the engine's own stored values. Nothing here writes.
 *
 * The questions in the plan: organisation, who signs in and orders, who pays, limit unit, over the limit, approval, invoice, delivery.
 * Free values (numbers, days, names, prices, levels) are not choices and are not here.
 */
final class SetupChoices
{
    public const ORG = ['one' => 'One place', 'sites' => 'Several sites', 'branches' => 'A head office with branches'];

    public const ORG_TIPS = [
        'one' => 'One account for the whole client, with no branches. Every order goes to that one place, so delivery is not asked.',
        'sites' => 'The client has several sites under one head office. You are asked where orders go.',
        'branches' => 'A head office with branches under it. You are asked who gets the invoice and where orders go.',
    ];

    /** Who signs in and orders (the who_orders value). */
    public const WHO = ['people' => 'Everyone orders for themselves', 'others' => 'Only managers, for their staff', 'both' => 'Both'];

    public const WHO_TIPS = [
        'people' => 'Every person has their own sign-in and orders for themselves. Managers do not order for others.',
        'others' => 'Staff get no sign-in. Managers order for them, and staff can’t pay by card.',
        'both' => 'People can order for themselves, and managers can also order for their staff.',
    ];

    /** Who pays (the payer_model value). */
    public const PAYS = ['employer' => 'The company, for everything', 'allowance' => 'The company, up to a limit', 'person' => 'Each person'];

    public const PAYS_TIPS = [
        'employer' => 'The company pays every order, and nobody pays by card. An order goes through the person’s allowance first for the products it covers, then the company pays the rest. You are asked whether orders need approval.',
        'allowance' => 'The company pays up to a limit for each person. You are asked what the limit is counted in and what happens past it.',
        'person' => 'Each person pays by card at checkout. There is no limit and no company invoice.',
    ];

    public const UNIT = ['items' => 'Items', 'money' => 'Money'];

    public const UNIT_TIPS = [
        'items' => 'The limit is a number of items for each person. You enter the number in Details.',
        'money' => 'The limit is a dollar amount for each person, GST included. You enter the amount in Allowance set-up. Tick both and both limits apply.',
    ];

    /** The "card for extras" switch, in the words of the over-the-limit question. */
    public const CARD = 'They pay the extra by card';

    public const CARD_TIP = 'The company is invoiced up to the limit. The person pays the rest by card.';

    public const REFUSE = 'It isn’t allowed';

    public const REFUSE_TIP = 'An order past the limit is stopped. The person can’t pay the extra.';

    /** Who approves an order over the limit (the over_allocation_approver value). */
    public const OVER_APPROVER = ['client_admin' => 'The main admin approves it', 'su' => 'Southern Uniforms approves it'];

    public const OVER_APPROVER_TIPS = [
        'client_admin' => 'An order past the limit waits until the main admin approves it.',
        'su' => 'An order past the limit waits until Southern Uniforms approves it.',
    ];

    /** Who approves, by name (summaries and messages). */
    public const APPROVER_NAMES = ['su' => 'Southern Uniforms', 'client_admin' => 'The main admin'];

    /** Do orders need approval (the approval mode). The first three are the choices when the company pays for everything. */
    public const APPROVAL = ['none' => 'No', 'client_admin' => 'The main admin approves every order', 'su' => 'Southern Uniforms approves every order'];

    public const APPROVAL_TIPS = [
        'none' => 'Orders are sent as soon as they are placed. Nobody is asked to approve.',
        'client_admin' => 'Every order waits until the main admin approves it.',
        'su' => 'Every order waits until Southern Uniforms approves it.',
        'over_allocation_only' => 'Orders inside the limit go straight through. An order past it waits for approval.',
    ];

    public const APPROVAL_OVER = 'Only orders over the limit need approval';

    /** Older engine modes that are no longer offered. They still work, so a contract that has one keeps running, but it is not a choice. */
    public const APPROVAL_RETIRED = ['both' => 'The main admin approves first, then Southern Uniforms'];

    public const INV = ['head' => 'Head office, one invoice'];

    public const INV_TIPS = [
        'head' => 'One invoice goes to head office for everything.',
    ];

    /** Invoice choices the engine can’t do yet: shown disabled, and refused on the server (plan 5b: piece 6). */
    public const INV_SOON = ['branch' => 'Each branch, itemised by site'];

    public const INV_SOON_TIPS = [
        'branch' => 'Coming later: each branch will get its own invoice, itemised by site.',
    ];

    /** Where orders go (the delivery destination values the engine has). */
    public const DELIVERY = ['branch' => 'Each person’s site', 'sub_agent' => 'The sub-agent’s own address', 'person' => 'Each person’s home'];

    public const DELIVERY_TIPS = [
        'branch' => 'Orders go to the address of the person’s branch or site.',
        'sub_agent' => 'Orders go to the address of the sub-agent the person sits under.',
        'person' => 'Orders go to the person’s own address (home delivery). It is offered only when you tick it.',
    ];

    /** Delivery choices the engine can’t do yet: shown disabled, and refused on the server (plan 5b: piece 13). */
    public const DELIVERY_SOON = ['dates' => 'Each site on set dates', 'head' => 'Head office'];

    public const DELIVERY_SOON_TIPS = [
        'dates' => 'Coming later: orders will be grouped and sent to each site on set dates.',
        'head' => 'Coming later: every order will go to head office, whatever the person’s site.',
    ];

    /** "Is the limit the same for everyone?" choices the engine can’t do yet: the limit can only differ by a built-in staff list (piece 7). */
    public const DIFF_SOON = ['other' => 'Differs by something else'];

    public const DIFF_SOON_TIPS = [
        'other' => 'Coming later: the limit will be set for each value of a detail you name. For now it can differ by department, job title or employment type.',
    ];

    /**
     * The approval modes a contract with this payer model may have (null: not chosen yet, so every choice).
     *
     * @return list<string>
     */
    public static function approvalFor(?string $payer): array
    {
        return match ($payer) {
            'employer' => array_keys(self::APPROVAL),
            'allowance' => ['none', 'over_allocation_only'],
            'person' => ['none'],
            default => [...array_keys(self::APPROVAL), 'over_allocation_only'],
        };
    }

    /** @return array<string, string> mode => label */
    public static function approvalLabels(): array
    {
        return [...self::APPROVAL, 'over_allocation_only' => self::APPROVAL_OVER];
    }

    /**
     * The answer to "what happens when someone goes over the limit?" a contract's settings make: card, refuse, client_admin or su. Null when
     * the settings are not one of the choices.
     *
     * @param  array<string, mixed>  $pays  the who_pays data
     * @param  array<string, mixed>  $approval  the approval data
     */
    public static function overTheLimit(array $pays, array $approval, ?string $who): ?string
    {
        $card = ($pays['card_extras_allowed'] ?? false) === true;
        $mode = $approval['mode'] ?? null;

        if ($mode === 'none') {
            return $card ? ($who === 'others' ? null : 'card') : 'refuse';
        }

        if ($mode === 'over_allocation_only' && ! $card && in_array($approval['over_allocation_approver'] ?? null, array_keys(self::OVER_APPROVER), true)) {
            return (string) $approval['over_allocation_approver'];
        }

        return null;
    }

    /** @return list<string> the labels of the over-the-limit choices, as a person may pick them */
    public static function overLabels(?string $who): array
    {
        return [...($who === 'others' ? [] : [self::CARD]), ...array_values(self::OVER_APPROVER), self::REFUSE];
    }

    /**
     * What a contract's stored settings hold that is not one of the choices, so a person must choose before it goes live. Nothing is changed.
     *
     * @param  array<string, array<string, mixed>>  $data  the engine blocks' data by block type
     * @param  bool  $hasLimit  the Allowance block is saved with its period and an allowance rule gives people a quantity
     * @return list<array{component: string, text: string}>
     */
    public static function problems(array $data, bool $hasLimit): array
    {
        $pays = (array) ($data['who_pays'] ?? []);
        $approval = (array) ($data['approval'] ?? []);
        $delivery = (array) ($data['delivery'] ?? []);
        $who = $data['structure_limits']['who_orders'] ?? ($data['who_can_order']['who_orders'] ?? null);
        $who = is_string($who) ? $who : null;
        $payer = isset($pays['payer_model']) && is_string($pays['payer_model']) ? $pays['payer_model'] : null;
        $out = [];

        if ($pays !== []) {
            $offered = array_diff_key(self::PAYS, $who === 'others' ? ['person' => 1] : []);

            if ($payer === null || ! isset($offered[$payer])) {
                $out[] = ['component' => 'who_pays', 'text' => self::chooseOne($offered)];
            } elseif ($payer === 'allowance' && ! $hasLimit) {
                $out[] = ['component' => 'who_pays', 'text' => 'set the limit, or change who pays'];
            } elseif ($payer === 'allowance' && $approval !== [] && in_array($approval['mode'] ?? null, self::approvalFor('allowance'), true) && self::overTheLimit($pays, $approval, $who) === null) {
                $out[] = ['component' => 'who_pays', 'text' => self::chooseOne(self::overLabels($who))];
            }
        }

        if ($approval !== []) {
            $mode = $approval['mode'] ?? null;
            $allowed = self::approvalFor($payer);

            if (! is_string($mode) || ! in_array($mode, $allowed, true)) {
                $out[] = ['component' => 'approval', 'text' => self::chooseOne(array_intersect_key(self::approvalLabels(), array_flip($allowed)))];
            }
        }

        if ($who === 'others' && in_array('person', (array) ($delivery['destinations'] ?? []), true)) {
            $out[] = ['component' => 'delivery', 'text' => self::chooseOne(array_diff_key(self::DELIVERY, ['person' => 1]))];
        }

        return $out;
    }

    /** Who approves, by name, inside a sentence: "Southern Uniforms" or "the main admin". */
    public static function approverIn(string $kind): string
    {
        return $kind === 'su' ? self::APPROVER_NAMES['su'] : mb_strtolower(self::APPROVER_NAMES['client_admin']);
    }

    /** The sentence for who pays, for summaries on staff and client screens. */
    public static function payerLine(?string $payer, bool $card): ?string
    {
        return match ($payer) {
            'allowance' => 'The company pays up to each person’s limit. '.($card ? self::CARD : 'An order over the limit isn’t allowed').'.',
            'employer' => 'The company pays for every order.',
            'person' => 'Each person pays for every order by card.',
            default => null,
        };
    }

    /** The sentence for approval, for summaries on staff and client screens. */
    public static function approvalLine(?string $mode, ?string $approver): ?string
    {
        return match ($mode) {
            'none' => 'Orders go straight through, with no approval.',
            'over_allocation_only' => 'An order over the limit waits until '.(isset(self::APPROVER_NAMES[$approver ?? 'su']) ? self::approverIn($approver ?? 'su') : 'an approver').' approves it.',
            'su', 'client_admin' => self::APPROVAL[$mode].'.',
            'both' => self::APPROVAL_RETIRED['both'].'.',
            default => null,
        };
    }

    /** @param  array<array-key, string>  $labels */
    public static function chooseOne(array $labels): string
    {
        $labels = array_values($labels);
        $last = array_pop($labels);

        return 'choose '.($labels === [] ? '' : implode(', ', $labels).', or ').$last;
    }

    /**
     * The engine blocks of the contract in context, as data by block type (what is stored now).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function storedData(): array
    {
        $data = [];

        foreach (ContractPart::query()->get() as $part) {
            foreach ((array) $part->blocks as $block) {
                $block['type'] !== BlueprintBlock::TYPE && $data[$block['type']] = $block['data'];
            }
        }

        return $data;
    }

    /** The contract in context's payer model as stored, or null. */
    public static function storedPayer(): ?string
    {
        $payer = self::storedData()['who_pays']['payer_model'] ?? null;

        return is_string($payer) ? $payer : null;
    }
}
