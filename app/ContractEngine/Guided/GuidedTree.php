<?php

namespace App\ContractEngine\Guided;

use Illuminate\Validation\ValidationException;

/**
 * The guided new-contract assistant's question tree (plan 1c). One place holds the questions, their choices, the skip rules, the
 * replies and the "Set up so far" lines, so the screen and the server read the same tree. Nothing here writes.
 *
 * Answers are keyed by question: name (text), org, who, pays, unit (list of items/money), above, diff (+ diff_name for "something else"),
 * inv, goes. The server accepts an answer only for the question being asked next, with one of that question's choices.
 */
final class GuidedTree
{
    public const MAX_NAME = 120;

    public const MAX_OWN = 60;

    /** The built-in Staff details names a "something else" field may not repeat. */
    public const TAKEN_NAMES = ['department', 'job title', 'employment type'];

    private const ORG = ['one' => 'One place', 'sites' => 'Several sites', 'branches' => 'A head office with branches'];

    private const ORG_TIPS = [
        'one' => 'One account for the whole client, with no branches. Every order goes to that one place, so delivery is not asked.',
        'sites' => 'The client has several sites under one head office. You are asked where orders go.',
        'branches' => 'A head office with branches under it. You are asked who gets the invoice and where orders go.',
    ];

    private const WHO = ['people' => 'Everyone orders for themselves', 'others' => 'Only managers, for their staff', 'both' => 'Both'];

    private const WHO_TIPS = [
        'people' => 'Every person has their own sign-in and orders for themselves.',
        'others' => 'Staff get no sign-in and managers order for them. Staff then can’t pay by card, so those choices are taken out.',
        'both' => 'People can order for themselves, and managers can also order for their staff.',
    ];

    private const PAYS = ['employer' => 'The company, for everything', 'limit' => 'The company, up to a limit', 'person' => 'Each person'];

    private const PAYS_TIPS = [
        'employer' => 'The company pays every order. There is no limit, so nothing needs approving.',
        'limit' => 'The company pays up to a limit for each person. You are asked what the limit is counted in and what happens past it.',
        'person' => 'Each person pays by card at checkout. There is no limit and no company invoice.',
    ];

    private const UNIT = ['items' => 'Items', 'money' => 'Money'];

    private const UNIT_TIPS = [
        'items' => 'The limit is a number of items for each person. You enter the number in Details.',
        'money' => 'The limit is a dollar amount for each person. Dollar limits are not available yet, so this is recorded in Notes.',
    ];

    private const ABOVE_TIPS = [
        'card' => 'The company is invoiced up to the limit. The person pays the rest by card.',
        'approve' => 'An order past the limit waits until it is approved.',
        'refuse' => 'An order past the limit is stopped. The person can’t pay the extra.',
    ];

    private const DIFF = ['same' => 'Same for everyone', 'job_title' => 'Differs by job title', 'department' => 'Differs by department', 'employment_type' => 'Differs by employment type', 'other' => 'Differs by something else'];

    private const DIFF_TIPS = [
        'same' => 'One limit for everyone. No staff lists are needed.',
        'job_title' => 'Adds Job title to each person, and the limit can be set for each job title.',
        'department' => 'Adds Department to each person, and the limit can be set for each department.',
        'employment_type' => 'Adds Employment type to each person, and the limit can be set for each type.',
        'other' => 'Adds a detail you name to each person. The limit can’t yet be set by it, so this is recorded in Notes.',
    ];

    private const INV = ['head' => 'Head office, one invoice', 'branch' => 'Each branch, itemised by site'];

    private const INV_TIPS = [
        'head' => 'One invoice goes to head office for everything.',
        'branch' => 'Each branch gets its own invoice, itemised by site. Separate branch invoices are not available yet, so this is recorded in Notes.',
    ];

    private const GOES = ['site' => 'Each person’s site', 'dates' => 'Each site on set dates', 'head' => 'Head office', 'home' => 'Each person’s home'];

    private const GOES_TIPS = [
        'site' => 'Orders go to the address of the person’s site.',
        'dates' => 'Orders are grouped and sent to each site on set dates. Set dates are not available yet, so they are recorded in Notes.',
        'head' => 'Every order goes to head office. A separate head office delivery is not available yet, so it is recorded in Notes.',
        'home' => 'Orders go to the person’s own address. It is offered because you chose it.',
    ];

    /**
     * The questions to ask, in order, for these answers. Every skip rule lives here.
     *
     * @param  array<string, mixed>  $answers
     * @return list<string>
     */
    public static function order(array $answers): array
    {
        $order = ['name', 'org', 'who', 'pays'];
        $limit = ($answers['pays'] ?? null) === 'limit';

        if ($limit) {
            array_push($order, 'unit', 'above', 'diff');
        }

        if (($answers['org'] ?? null) === 'branches' && ($answers['pays'] ?? null) !== 'person') {
            $order[] = 'inv';
        }

        if (($answers['org'] ?? 'one') !== 'one') {
            $order[] = 'goes';
        }

        return $order;
    }

    /**
     * The question asked next, or null when every question is answered.
     *
     * @param  array<string, mixed>  $answers
     */
    public static function next(array $answers): ?string
    {
        foreach (self::order($answers) as $key) {
            if (! array_key_exists($key, $answers)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The question as the screen draws it.
     *
     * @param  array<string, mixed>  $answers
     * @return array{key: string, text: string, kind: string, choices: array<string, array{label: string, tip: string}>}
     */
    public static function question(string $key, array $answers): array
    {
        $client = trim((string) ($answers['name'] ?? '')) ?: 'the client';

        return match ($key) {
            'name' => ['key' => $key, 'text' => 'Who is the contract for?', 'kind' => 'name', 'choices' => []],
            'org' => ['key' => $key, 'text' => "How is {$client} organised?", 'kind' => 'one', 'choices' => self::lines(self::ORG, self::ORG_TIPS)],
            'who' => ['key' => $key, 'text' => 'Who signs in and orders?', 'kind' => 'one', 'choices' => self::lines(self::WHO, self::WHO_TIPS)],
            'pays' => ['key' => $key, 'text' => 'Who pays for orders?', 'kind' => 'one', 'choices' => self::choicesOf('pays', $answers)],
            'unit' => ['key' => $key, 'text' => 'What is the limit counted in?', 'kind' => 'many', 'choices' => self::lines(self::UNIT, self::UNIT_TIPS)],
            'above' => ['key' => $key, 'text' => 'What happens when someone goes over the limit?', 'kind' => 'one', 'choices' => self::choicesOf('above', $answers)],
            'diff' => ['key' => $key, 'text' => 'Is the limit the same for everyone?', 'kind' => 'one', 'choices' => self::lines(self::DIFF, self::DIFF_TIPS)],
            'inv' => ['key' => $key, 'text' => 'Who gets the invoice?', 'kind' => 'one', 'choices' => self::lines(self::INV, self::INV_TIPS)],
            default => ['key' => $key, 'text' => 'Where do orders go?', 'kind' => 'one', 'choices' => self::choicesOf('goes', $answers)],
        };
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return array<string, array{label: string, tip: string}>
     */
    private static function choicesOf(string $key, array $answers): array
    {
        $only = ($answers['who'] ?? null) === 'others';
        $head = ($answers['org'] ?? null) === 'branches' ? 'Head office' : 'The main admin';

        return match ($key) {
            'pays' => self::lines(self::PAYS, self::PAYS_TIPS, $only ? ['person'] : []),
            'above' => self::lines(
                [...($only ? [] : ['card' => 'They pay the extra by card']), 'approve' => "{$head} approves it", 'refuse' => 'It isn’t allowed'],
                self::ABOVE_TIPS,
            ),
            default => self::lines(self::GOES, self::GOES_TIPS, $only ? ['home'] : []),
        };
    }

    /**
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $tips
     * @param  list<string>  $drop
     * @return array<string, array{label: string, tip: string}>
     */
    private static function lines(array $labels, array $tips, array $drop = []): array
    {
        $out = [];

        foreach ($labels as $key => $label) {
            in_array($key, $drop, true) || $out[$key] = ['label' => $label, 'tip' => $tips[$key]];
        }

        return $out;
    }

    /**
     * Accepts one answer for the question being asked and returns the answers with it added. Refuses an answer for any other question
     * (an unasked one included) and any value that is not one of that question's choices.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function accept(array $answers, string $key, mixed $value, ?string $own = null): array
    {
        if (self::next($answers) !== $key) {
            throw ValidationException::withMessages(['answer' => 'That question isn’t being asked.']);
        }

        $question = self::question($key, $answers);
        $field = "answers.{$key}";

        if ($question['kind'] === 'name') {
            $text = trim((string) preg_replace('/\p{Cc}/u', '', is_string($value) ? $value : ''));

            if ($text === '' || mb_strlen($text) > self::MAX_NAME) {
                throw ValidationException::withMessages([$field => 'Enter the client’s name, up to '.self::MAX_NAME.' characters.']);
            }

            return [...$answers, $key => $text];
        }

        $allowed = array_keys($question['choices']);

        if ($question['kind'] === 'many') {
            $given = is_array($value) ? array_values(array_unique($value)) : [];
            $given = array_values(array_filter($allowed, fn (string $choice): bool => in_array($choice, $given, true)));

            if ($given === [] || count($given) !== count(array_unique(is_array($value) ? $value : []))) {
                throw ValidationException::withMessages([$field => 'Tick at least one choice.']);
            }

            return [...$answers, $key => $given];
        }

        if (! is_string($value) || ! in_array($value, $allowed, true)) {
            throw ValidationException::withMessages([$field => 'Pick one of the choices.']);
        }

        $next = [...$answers, $key => $value];

        if ($key === 'diff' && $value === 'other') {
            $name = trim((string) preg_replace('/\p{Cc}/u', '', (string) $own));

            if ($name === '' || mb_strlen($name) > self::MAX_OWN) {
                throw ValidationException::withMessages(['own' => 'Name the detail, up to '.self::MAX_OWN.' characters.']);
            }

            if (in_array(mb_strtolower($name), self::TAKEN_NAMES, true)) {
                throw ValidationException::withMessages(['own' => "“{$name}” is already a choice above. Pick it there."]);
            }

            $next['diff_name'] = $name;
        }

        return $next;
    }

    /**
     * Checks a whole set of answers, as sent from the screen to Create: every asked question answered, none unasked, every value a
     * choice. Returns the clean answers.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validate(array $answers): array
    {
        $clean = [];

        foreach (self::order($answers) as $key) {
            // Each answer is judged with the answers before it, so a choice an earlier answer removed is refused.
            if (! array_key_exists($key, $answers)) {
                throw ValidationException::withMessages(['answer' => 'Answer every question first.']);
            }

            $clean = self::accept($clean, $key, $answers[$key], is_string($answers['diff_name'] ?? null) ? $answers['diff_name'] : null);
        }

        $known = [...self::order($clean), 'diff_name'];

        foreach (array_keys($answers) as $key) {
            if (! in_array($key, $known, true) || ($key === 'diff_name' && ($clean['diff'] ?? null) !== 'other')) {
                throw ValidationException::withMessages(['answer' => 'An answer was given for a question that is not asked.']);
            }
        }

        return $clean;
    }

    /**
     * The answers with the given question and everything after it taken away (Change). Answers for questions the earlier answers no
     * longer ask are dropped too.
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, mixed>
     */
    public static function clearFrom(array $answers, string $key): array
    {
        $kept = [];

        foreach (self::order($answers) as $asked) {
            if ($asked === $key) {
                break;
            }

            if (array_key_exists($asked, $answers)) {
                $kept[$asked] = $answers[$asked];
                $asked === 'diff' && isset($answers['diff_name']) && $kept['diff_name'] = $answers['diff_name'];
            }
        }

        return $kept;
    }

    /**
     * What an answer reads as, for the list of answers.
     *
     * @param  array<string, mixed>  $answers
     */
    public static function label(string $key, array $answers): string
    {
        $value = $answers[$key] ?? null;

        if ($key === 'name') {
            return (string) $value;
        }

        if ($key === 'diff' && $value === 'other') {
            return 'Differs by '.mb_strtolower((string) ($answers['diff_name'] ?? 'something else'));
        }

        $question = self::question($key, $answers);

        return implode(' and ', array_map(fn (string $choice): string => $question['choices'][$choice]['label'] ?? $choice, (array) $value));
    }

    /**
     * The short reply after an answer: what was understood and what is not asked now.
     *
     * @param  array<string, mixed>  $answers
     */
    public static function ack(string $key, array $answers): string
    {
        $v = $answers[$key] ?? null;
        $name = (string) ($answers['name'] ?? '');

        return match ($key) {
            'name' => "Thanks. I’ll set up {$name}.",
            'org' => match ($v) {
                'one' => 'One place, so every order goes there. I won’t ask about delivery.',
                'sites' => 'Several sites. I’ll ask where orders go.',
                default => 'Branches. I’ll ask who gets the invoice and where orders go.',
            },
            'who' => match ($v) {
                'others' => 'Staff won’t sign in, so they can’t pay by card. I’ve taken those choices out.',
                'both' => 'People order for themselves, and managers can order for others.',
                default => 'Everyone gets a sign-in and orders for themselves.',
            },
            'pays' => match ($v) {
                'person' => 'Each person pays at checkout, so there’s no limit and no company invoice.',
                'employer' => 'No limit, so nothing needs approving.',
                default => 'A limit. Three quick follow-ups about it.',
            },
            'unit' => 'Counted in '.mb_strtolower(self::label('unit', $answers)).'. The amounts go in Details.',
            'above' => match ($v) {
                'card' => 'The company is invoiced up to the limit; the person pays the rest.',
                'refuse' => 'Orders over the limit will be stopped.',
                default => 'Orders over the limit wait for approval.',
            },
            'diff' => match ($v) {
                'same' => 'One limit for everyone.',
                'other' => 'I’ve added '.($answers['diff_name'] ?? 'your own detail').' to each person.',
                default => 'I’ve added '.str_replace('_', ' ', (string) $v).' to each person, and the limit can be set for each.',
            },
            'inv' => $v === 'head' ? 'One invoice to head office.' : 'Each branch gets its own invoice, itemised by site.',
            default => $v === 'dates' ? 'Orders are grouped and sent to each site on set dates.' : 'Orders go to '.mb_strtolower(self::label('goes', $answers)).'.',
        };
    }

    /**
     * The "Set up so far" lines.
     *
     * @param  array<string, mixed>  $answers
     * @return list<string>
     */
    public static function summary(array $answers): array
    {
        $titles = ['name' => 'Client', 'org' => 'People and places', 'who' => 'Sign-in', 'pays' => 'Who pays', 'unit' => 'Limit in', 'above' => 'Over the limit', 'diff' => 'Limit', 'inv' => 'Invoice', 'goes' => 'Delivery'];
        $lines = [];

        foreach (self::order($answers) as $key) {
            if (array_key_exists($key, $answers)) {
                $text = self::label($key, $answers);
                $lines[] = $titles[$key].': '.($key === 'name' ? $text : mb_strtolower($text));
            }
        }

        return $lines;
    }
}
