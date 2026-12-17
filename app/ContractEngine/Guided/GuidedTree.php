<?php

namespace App\ContractEngine\Guided;

use App\Lunar\Models\Product;
use App\Lunar\Staff\ContractCatalogueWrites;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The guided new-contract assistant's question tree (plan 1c). One place holds the questions, their choices, the skip rules, the
 * replies and the "Set up so far" lines, so the screen and the server read the same tree. Nothing here writes.
 *
 * The choices and their words come from SetupChoices, the one source the Details cards and the client screens read too.
 *
 * Answers are keyed by question: name (text), org, who, pays (employer, allowance or person), unit (list of items/money), above (card,
 * client_admin, su or refuse), diff, appr (only when the company pays for everything), inv, goes (a list of places) and first (which is
 * offered first, when two or more are ticked). The server accepts an answer only for the question being asked next, with one of that
 * question's choices. A choice the engine can't do yet is listed with `soon` set: the screen shows it disabled with a "Coming later" tip
 * (plan 5b), and the server refuses it. It is never accepted and recorded as if it worked.
 */
final class GuidedTree
{
    public const MAX_NAME = 120;

    /**
     * The value questions at the end (owner, 17/12/2026): the only things with no safe default, so the only things asked beyond the choices.
     * The limit amount is asked only when the company pays up to a limit. All of them are asked only when the screen passes $withValues.
     */
    public const VALUE_KEYS = ['limit', 'contact', 'products'];

    public const MAX_LIMIT_CENTS = 100_000_000;

    public const MAX_LIMIT_ITEMS = 999;

    public const MAX_PRODUCTS = 50;

    private const DIFF = ['same' => 'Same for everyone', 'job_title' => 'Differs by job title', 'department' => 'Differs by department', 'employment_type' => 'Differs by employment type'];

    private const DIFF_TIPS = [
        'same' => 'One limit for everyone. No staff lists are needed.',
        'job_title' => 'Adds Job title to each person, and the limit can be set for each job title.',
        'department' => 'Adds Department to each person, and the limit can be set for each department.',
        'employment_type' => 'Adds Employment type to each person, and the limit can be set for each type.',
    ];

    /**
     * The questions to ask, in order, for these answers. Every skip rule lives here.
     *
     * @param  array<string, mixed>  $answers
     * @param  bool  $withValues  also ask the main contact and the products, after every other question
     * @return list<string>
     */
    public static function order(array $answers, bool $withValues = false): array
    {
        $order = ['name', 'org', 'who', 'pays'];
        $pays = $answers['pays'] ?? null;

        if ($pays === 'allowance') {
            array_push($order, 'unit', 'above', 'diff');
        }

        if ($pays === 'employer') {
            $order[] = 'appr';
        }

        if (($answers['org'] ?? null) === 'branches' && ($answers['pays'] ?? null) !== 'person') {
            $order[] = 'inv';
        }

        if (($answers['org'] ?? 'one') !== 'one') {
            $order[] = 'goes';

            if (count((array) ($answers['goes'] ?? [])) >= 2) {
                $order[] = 'first';
            }
        }

        return $withValues ? [...$order, ...array_values(array_filter(self::VALUE_KEYS, fn (string $key): bool => $key !== 'limit' || $pays === 'allowance'))] : $order;
    }

    /**
     * The question asked next, or null when every question is answered.
     *
     * @param  array<string, mixed>  $answers
     */
    public static function next(array $answers, bool $withValues = false): ?string
    {
        foreach (self::order($answers, $withValues) as $key) {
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
     * @return array{key: string, text: string, kind: string, tip?: string, choices: array<string, array{label: string, tip: string, soon?: true}>}
     */
    public static function question(string $key, array $answers): array
    {
        $client = trim((string) ($answers['name'] ?? '')) ?: 'the client';

        return match ($key) {
            'name' => ['key' => $key, 'text' => 'Who is the contract for?', 'kind' => 'name', 'choices' => []],
            'limit' => ['key' => $key, 'text' => 'How much is each person’s limit?', 'kind' => 'limit', 'tip' => 'The same for everyone to start with. Money is in dollars, GST included. To give a job title, department or employment type its own limit, change it in Allowance set-up.', 'choices' => []],
            'contact' => ['key' => $key, 'text' => 'Who is the main contact?', 'kind' => 'contact', 'tip' => 'They are the client’s contact, the main admin who gets the invitation to sign in, and the person invoices go to. You can change any of these later in Details.', 'choices' => []],
            'products' => ['key' => $key, 'text' => 'Which products do they get?', 'kind' => 'products', 'tip' => 'Search the active catalogue and tick the products. Each starts at its catalogue price. You can change the products and prices later in Details.', 'choices' => []],
            'org' => ['key' => $key, 'text' => "How is {$client} organised?", 'kind' => 'one', 'choices' => self::lines(SetupChoices::ORG, SetupChoices::ORG_TIPS)],
            'who' => ['key' => $key, 'text' => 'Who signs in and orders?', 'kind' => 'one', 'choices' => self::lines(SetupChoices::WHO, SetupChoices::WHO_TIPS)],
            'pays' => ['key' => $key, 'text' => 'Who pays for orders?', 'kind' => 'one', 'choices' => self::choicesOf('pays', $answers)],
            'unit' => ['key' => $key, 'text' => 'What is the limit counted in?', 'kind' => 'many', 'choices' => self::lines(SetupChoices::UNIT, SetupChoices::UNIT_TIPS)],
            'above' => ['key' => $key, 'text' => 'What happens when someone goes over the limit?', 'kind' => 'one', 'choices' => self::choicesOf('above', $answers)],
            'diff' => ['key' => $key, 'text' => 'Is the limit the same for everyone?', 'kind' => 'one', 'choices' => [...self::lines(self::DIFF, self::DIFF_TIPS), ...self::soon(SetupChoices::DIFF_SOON, SetupChoices::DIFF_SOON_TIPS)]],
            'appr' => ['key' => $key, 'text' => 'Do orders need approval?', 'kind' => 'one', 'choices' => self::lines(SetupChoices::APPROVAL, SetupChoices::APPROVAL_TIPS)],
            'inv' => ['key' => $key, 'text' => 'Who gets the invoice?', 'kind' => 'one', 'choices' => [...self::lines(SetupChoices::INV, SetupChoices::INV_TIPS), ...self::soon(SetupChoices::INV_SOON, SetupChoices::INV_SOON_TIPS)]],
            'first' => ['key' => $key, 'text' => 'Which is offered first at checkout?', 'kind' => 'one', 'choices' => array_intersect_key(self::choicesOf('goes', $answers), array_flip((array) ($answers['goes'] ?? [])))],
            default => ['key' => $key, 'text' => 'Where do orders go?', 'kind' => 'many', 'choices' => self::choicesOf('goes', $answers)],
        };
    }

    /**
     * @param  array<string, mixed>  $answers
     * @return array<string, array{label: string, tip: string, soon?: true}>
     */
    private static function choicesOf(string $key, array $answers): array
    {
        $only = ($answers['who'] ?? null) === 'others';

        return match ($key) {
            'pays' => self::lines(SetupChoices::PAYS, SetupChoices::PAYS_TIPS, $only ? ['person'] : []),
            'above' => [
                ...($only ? [] : ['card' => ['label' => SetupChoices::CARD, 'tip' => SetupChoices::CARD_TIP]]),
                ...self::lines(SetupChoices::OVER_APPROVER, SetupChoices::OVER_APPROVER_TIPS),
                'refuse' => ['label' => SetupChoices::REFUSE, 'tip' => SetupChoices::REFUSE_TIP],
            ],
            default => [...self::lines(SetupChoices::DELIVERY, SetupChoices::DELIVERY_TIPS, $only ? ['person'] : []), ...self::soon(SetupChoices::DELIVERY_SOON, SetupChoices::DELIVERY_SOON_TIPS)],
        };
    }

    /**
     * Choices the engine can't do yet, marked `soon`: shown disabled and refused by accept().
     *
     * @param  array<string, string>  $labels
     * @param  array<string, string>  $tips
     * @return array<string, array{label: string, tip: string, soon: true}>
     */
    private static function soon(array $labels, array $tips): array
    {
        $out = [];

        foreach ($labels as $key => $label) {
            $out[$key] = ['label' => $label, 'tip' => $tips[$key], 'soon' => true];
        }

        return $out;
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
    public static function accept(array $answers, string $key, mixed $value, bool $withValues = false): array
    {
        if (self::next($answers, $withValues) !== $key) {
            throw ValidationException::withMessages(['answer' => 'That question isn’t being asked.']);
        }

        $question = self::question($key, $answers);
        $field = "answers.{$key}";

        if ($question['kind'] === 'limit') {
            return [...$answers, $key => self::limit($value, (array) ($answers['unit'] ?? []))];
        }

        if ($question['kind'] === 'contact') {
            return [...$answers, $key => self::contact($value)];
        }

        if ($question['kind'] === 'products') {
            return [...$answers, $key => self::products($value)];
        }

        if ($question['kind'] === 'name') {
            $text = trim((string) preg_replace('/\p{Cc}/u', '', is_string($value) ? $value : ''));

            if ($text === '' || mb_strlen($text) > self::MAX_NAME) {
                throw ValidationException::withMessages([$field => 'Enter the client’s name, up to '.self::MAX_NAME.' characters.']);
            }

            return [...$answers, $key => $text];
        }

        $allowed = array_keys(array_filter($question['choices'], fn (array $choice): bool => ! isset($choice['soon'])));
        $soon = array_keys(array_filter($question['choices'], fn (array $choice): bool => isset($choice['soon'])));
        $asked = is_array($value) ? $value : [$value];

        if (array_intersect($soon, array_filter($asked, 'is_string')) !== []) {
            throw ValidationException::withMessages([$field => 'That choice is coming later. Pick one of the others.']);
        }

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

        return [...$answers, $key => $value];
    }

    /**
     * The limit amount for each unit the limit is counted in: dollars (up to two decimals) for money, a whole number for items. Kept as
     * the cents or the count, so nothing downstream parses text.
     *
     * @param  list<string>  $units
     * @return array{money_cents?: int, items?: int}
     *
     * @throws ValidationException
     */
    private static function limit(mixed $value, array $units): array
    {
        $given = is_array($value) ? $value : [];
        $field = 'answers.limit';
        $out = [];

        if (in_array('money', $units, true)) {
            $dollars = is_string($given['money'] ?? null) || is_int($given['money'] ?? null) ? trim((string) $given['money']) : '';
            // An answer already accepted is kept as cents; Create checks the whole set again.
            $cents = is_int($given['money_cents'] ?? null) ? $given['money_cents'] : (preg_match('/^\d{1,7}(\.\d{1,2})?$/', $dollars) === 1 ? (int) round(((float) $dollars) * 100) : 0);

            if ($cents < 1 || $cents > self::MAX_LIMIT_CENTS) {
                throw ValidationException::withMessages([$field => 'Enter the money limit in dollars, more than $0.00 and up to $1,000,000.00.']);
            }

            $out['money_cents'] = $cents;
        }

        if (in_array('items', $units, true)) {
            $count = is_string($given['items'] ?? null) || is_int($given['items'] ?? null) ? trim((string) $given['items']) : '';

            if (preg_match('/^\d{1,3}$/', $count) !== 1 || (int) $count < 1 || (int) $count > self::MAX_LIMIT_ITEMS) {
                throw ValidationException::withMessages([$field => 'Enter the items limit as a whole number from 1 to '.self::MAX_LIMIT_ITEMS.'.']);
            }

            $out['items'] = (int) $count;
        }

        return $out;
    }

    /**
     * The main contact: a name and a valid email, kept as typed except for control characters and the email's case.
     *
     * @return array{name: string, email: string}
     *
     * @throws ValidationException
     */
    private static function contact(mixed $value): array
    {
        $given = is_array($value) ? $value : [];
        $name = trim((string) preg_replace('/\p{Cc}/u', '', is_string($given['name'] ?? null) ? $given['name'] : ''));
        $email = mb_strtolower(trim(is_string($given['email'] ?? null) ? $given['email'] : ''));
        $field = 'answers.contact';

        if ($name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessages([$field => 'Enter the main contact’s name, up to 100 characters.']);
        }

        if (Validator::make(['email' => $email], ['email' => ['required', 'email:rfc', 'max:150']])->fails()) {
            throw ValidationException::withMessages([$field => 'Enter a valid email address for the main contact.']);
        }

        return ['name' => $name, 'email' => $email];
    }

    /**
     * The products ticked: at least one, each in the active catalogue (published, not archived).
     *
     * @return list<int>
     *
     * @throws ValidationException
     */
    private static function products(mixed $value): array
    {
        $asked = is_array($value) ? array_values(array_unique(array_map('intval', array_filter($value, fn (mixed $id): bool => is_int($id) || (is_string($id) && ctype_digit($id)))))) : [];
        $field = 'answers.products';

        if ($asked === [] || count($asked) > self::MAX_PRODUCTS) {
            throw ValidationException::withMessages([$field => 'Tick at least one product, up to '.self::MAX_PRODUCTS.'.']);
        }

        $active = ContractCatalogueWrites::activeProductIds($asked);

        if (count($active) !== count($asked)) {
            throw ValidationException::withMessages([$field => 'Each product must be in the active catalogue.']);
        }

        return $active;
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
    public static function validate(array $answers, bool $withValues = false): array
    {
        $clean = [];

        foreach (self::order($answers, $withValues) as $key) {
            // Each answer is judged with the answers before it, so a choice an earlier answer removed is refused.
            if (! array_key_exists($key, $answers)) {
                throw ValidationException::withMessages(['answer' => 'Answer every question first.']);
            }

            $clean = self::accept($clean, $key, $answers[$key], $withValues);
        }

        $known = self::order($clean, $withValues);

        foreach (array_keys($answers) as $key) {
            if (! in_array($key, $known, true)) {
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
    public static function clearFrom(array $answers, string $key, bool $withValues = false): array
    {
        $kept = [];

        foreach (self::order($answers, $withValues) as $asked) {
            if ($asked === $key) {
                break;
            }

            if (array_key_exists($asked, $answers)) {
                $kept[$asked] = $answers[$asked];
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

        if ($key === 'limit') {
            return implode(', ', array_filter([isset($value['money_cents']) ? SetupChoices::UNIT['money'].': $'.number_format($value['money_cents'] / 100, 2) : null, isset($value['items']) ? SetupChoices::UNIT['items'].': '.$value['items'] : null]));
        }

        if ($key === 'contact') {
            return trim(($value['name'] ?? '').', '.($value['email'] ?? ''), ', ');
        }

        if ($key === 'products') {
            $names = Product::query()->whereKey((array) $value)->orderBy('id')->get()->map(fn (Product $product): string => (string) ($product->translateAttribute('name') ?: 'Product '.$product->id))->all();

            return implode(', ', $names);
        }

        $question = self::question($key, $answers);

        return implode(', ', array_map(fn (string $choice): string => $question['choices'][$choice]['label'] ?? $choice, (array) $value));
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
                'employer' => 'No limit. I’ll ask whether orders need approval.',
                default => 'A limit. Three quick follow-ups about it.',
            },
            'appr' => match ($v) {
                'client_admin' => 'Every order waits for the main admin to approve it.',
                'su' => 'Every order waits for Southern Uniforms to approve it.',
                default => 'No approval, so orders go straight through.',
            },
            'unit' => 'Counted in '.mb_strtolower(self::label('unit', $answers)).'.'.(count((array) $v) > 1 ? ' Both limits apply.' : '').' The amounts are set in Allowance set-up.',
            'above' => match ($v) {
                'card' => 'The company is invoiced up to the limit; the person pays the rest.',
                'refuse' => 'Orders over the limit will be stopped.',
                'su' => 'Orders over the limit wait for Southern Uniforms to approve them.',
                default => 'Orders over the limit wait for the main admin to approve them.',
            },
            'diff' => match ($v) {
                'same' => 'One limit for everyone.',
                default => 'I’ve added '.str_replace('_', ' ', (string) $v).' to each person, and the limit can be set for each.',
            },
            'limit' => 'The same limit for everyone to start with.',
            'contact' => ($answers['contact']['name'] ?? '').' is the main contact. I’ll invite them as the main admin, and invoices go to them.',
            'products' => count((array) ($answers['products'] ?? [])).' '.(count((array) ($answers['products'] ?? [])) === 1 ? 'product' : 'products').', each at its catalogue price.',
            'inv' => 'One invoice to head office.',
            'first' => self::label('first', $answers).' is offered first; people can still choose another.',
            default => count((array) $v) >= 2 ? 'Orders can go to '.mb_strtolower(self::label('goes', $answers)).'. I’ll ask which is offered first.' : 'Orders go to '.mb_strtolower(self::label('goes', $answers)).'.',
        };
    }

    /**
     * The "Set up so far" lines.
     *
     * @param  array<string, mixed>  $answers
     * @return list<string>
     */
    public static function summary(array $answers, bool $withValues = false): array
    {
        $titles = ['limit' => 'Limit amount', 'contact' => 'Main contact', 'products' => 'Products', 'name' => 'Client', 'org' => 'People and places', 'who' => 'Sign-in', 'pays' => 'Who pays', 'unit' => 'Limit in', 'above' => 'Over the limit', 'diff' => 'Limit', 'appr' => 'Approval', 'inv' => 'Invoice', 'goes' => 'Delivery', 'first' => 'Offered first'];
        $lines = [];

        foreach (self::order($answers, $withValues) as $key) {
            if (array_key_exists($key, $answers)) {
                $text = self::label($key, $answers);
                $lines[] = $titles[$key].': '.(in_array($key, ['name', 'limit', 'contact', 'products'], true) ? $text : mb_strtolower($text));
            }
        }

        return $lines;
    }
}
