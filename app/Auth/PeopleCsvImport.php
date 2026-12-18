<?php

namespace App\Auth;

use App\ContractEngine\AccountTree;
use App\ContractEngine\Components\StaffDetailFields;
use App\ContractEngine\StructureLimits;
use App\Exceptions\Refusal;
use App\Models\ClientRole;
use App\Models\Contract;
use App\People\PersonFieldValues;
use App\People\StaffDetailLists;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;
use Throwable;

/**
 * Bulk import of a contract's people from a CSV (columns: name, email, account, role, department, job title, employment type, and one for each field added to
 * Staff details, named by its label). Department, job title and employment type must be on the contract's Staff details lists. When only managers sign in
 * ("Who signs in and orders?"), a row with no email adds a person with no login (Recipients::addByStaff), never invited. Southern
 * Uniforms staff only, and only into a contract they may see. Every row is checked on its own and
 * shows its own error; a good row adds one person through ClientInvitations (the same rules and the
 * same audited models as adding one person; while the contract has no published version the invitation is held and no email goes out), a bad row adds nobody. Limits: 256 KB and 200 rows. An
 * account is matched by its name or its full path inside this contract only, so another contract's
 * accounts are never found. A name that starts like a spreadsheet formula is refused.
 *
 * A column is never dropped silently (plan 1d): a column that is not built in and not a Staff details field is listed first
 * (unknownColumns, with how many rows hold a value), and the import refuses until each one is answered "Add it" (a per-person text
 * field is added to Staff details through StaffDetailFields, which needs "Update contracts") or "Ignore it".
 */
final class PeopleCsvImport
{
    public const MAX_BYTES = 262144;

    public const MAX_ROWS = 200;

    private const REQUIRED = ['name', 'email', 'account'];

    /** The built-in columns besides the required ones: never read as the label of a field people added. */
    private const BUILT_IN = ['role', 'department', 'job title', 'employment type'];

    public const ADD = 'add';

    public const IGNORE = 'ignore';

    public function __construct(
        private readonly ClientInvitations $invitations,
        private readonly ContractContext $context,
        private readonly PersonFieldValues $values,
        private readonly StaffDetailLists $details,
        private readonly Recipients $recipients,
        private readonly StaffDetailFields $fields,
    ) {}

    /**
     * The columns of the file this contract does not have, with how many rows hold a value in each. Reads only; saves nothing.
     *
     * @return list<array{column: string, label: string, rows: int}> `column` is the lower-case name an answer is keyed by
     *
     * @throws ClientAccessRefused when the file itself is not usable
     */
    public function unknownColumns(Contract $contract, string $csv, Staff $by): array
    {
        $this->invitations->staffWhoMayInvite($by, $contract);
        [$labels, $rows] = $this->read($csv);

        return $this->context->run($contract, fn (): array => $this->unknownIn($labels, $rows));
    }

    /**
     * @param  array<string, string>  $answers  lower-case column name => ADD or IGNORE, for every column unknownColumns() lists
     * @return array{created: int, invited: int, held: int, without_login: int, errors: list<array{row: int, message: string}>}
     *
     * @throws ClientAccessRefused when the file itself is not usable, or an unknown column has no answer
     */
    public function import(Contract $contract, string $csv, bool $sendInvitations, Staff $by, array $answers = []): array
    {
        $this->invitations->staffWhoMayInvite($by, $contract); // refused before the file is read
        [$labels, $rows] = $this->read($csv);

        return $this->context->run($contract, function () use ($contract, $labels, $rows, $sendInvitations, $by, $answers): array {
            // Every unknown column is answered before anything is saved; the columns to add become Staff details fields first.
            $unknown = $this->unknownIn($labels, $rows);
            $unanswered = array_filter($unknown, fn (array $column): bool => ! in_array($answers[$column['column']] ?? null, [self::ADD, self::IGNORE], true));

            if ($unanswered !== []) {
                throw new ClientAccessRefused('This contract has no '.(count($unanswered) === 1 ? 'field' : 'fields').' for '.implode(', ', array_map(fn (array $column): string => '“'.$column['label'].'”', $unanswered)).'. Choose Add it or Ignore it for each.');
            }

            $toAdd = array_values(array_map(fn (array $column): string => $column['label'], array_filter($unknown, fn (array $column): bool => $answers[$column['column']] === self::ADD)));

            try {
                $this->fields->addText($toAdd, $by);
            } catch (Refusal $refused) {
                throw new ClientAccessRefused($refused->getMessage());
            } catch (ValidationException $invalid) {
                throw new ClientAccessRefused((string) collect($invalid->errors())->flatten()->first());
            }

            $accounts = $this->accountsByKey();
            $roles = ClientRole::query()->where('level', '<', ClientRole::MAIN_ADMIN_LEVEL)->orderBy('level')->orderBy('id')->get();
            $seen = [];
            $managersOnly = app(StructureLimits::class)->managersOnly();
            $result = ['created' => 0, 'invited' => 0, 'held' => 0, 'without_login' => 0, 'errors' => []];

            foreach ($rows as $number => $row) {
                $checked = $this->check($row, $accounts, $roles, $seen, $managersOnly);

                if (is_string($checked)) {
                    $result['errors'][] = ['row' => $number, 'message' => $checked];

                    continue;
                }

                $values = $this->extraValues($row);
                $details = $this->staffDetails($row);

                if (is_string($values) || is_string($details)) {
                    $result['errors'][] = ['row' => $number, 'message' => is_string($values) ? $values : (string) $details];

                    continue;
                }

                [$name, $email, $accountId, $roleId] = $checked;
                $email === null || $seen[$email] = true;

                try {
                    // With managers only, a row with no email is a staff member with no login: added, never invited, ordered for.
                    $person = $email === null
                        ? $this->recipients->addByStaff($contract, $name, $accountId, $roleId, $by)
                        : $this->invitations->inviteNewByStaff($contract, $name, $email, $accountId, $roleId, $by, $sendInvitations);
                    $values === [] || $this->values->set($person, $values);
                    $details === [] || $this->details->set($person, $details);
                    $result['created']++;

                    if ($email === null) {
                        $result['without_login']++;

                        continue;
                    }

                    $held = $sendInvitations && $this->invitations->holdsInvitations();
                    $result['invited'] += $sendInvitations && ! $held ? 1 : 0;
                    $result['held'] += $held ? 1 : 0;
                } catch (ClientAccessRefused $refused) {
                    $result['errors'][] = ['row' => $number, 'message' => $refused->getMessage()];
                } catch (AuthorizationException $refused) {
                    throw $refused; // access taken away part-way: stop, never skip on
                } catch (Throwable $failed) {
                    report($failed);
                    $result['errors'][] = ['row' => $number, 'message' => 'This row could not be added. Nothing was saved for it.'];
                }
            }

            return $result;
        });
    }

    /**
     * Checks the file and reads it.
     *
     * @return array{0: array<string, string>, 1: array<int, array<string, string>>} the column names as written (by lower-case name), and the rows
     *
     * @throws ClientAccessRefused
     */
    private function read(string $csv): array
    {
        if (strlen($csv) > self::MAX_BYTES) {
            throw new ClientAccessRefused('The file is too big. Keep it under 256 KB.');
        }

        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;

        if (! mb_check_encoding($csv, 'UTF-8')) {
            throw new ClientAccessRefused('Save the file as a CSV in UTF-8 and try again.');
        }

        $labels = [];
        $rows = $this->rows($csv, $labels);

        return [$labels, $rows];
    }

    /**
     * The columns that are neither built in nor a Staff details field the import fills in, with how many rows hold a value.
     *
     * @param  array<string, string>  $labels
     * @param  array<int, array<string, string>>  $rows
     * @return list<array{column: string, label: string, rows: int}>
     */
    private function unknownIn(array $labels, array $rows): array
    {
        $known = [...self::REQUIRED, ...self::BUILT_IN, ...array_merge(...array_values($this->details->importNames())), ...array_map(fn (array $field): string => mb_strtolower(trim((string) $field['label'])), $this->values->fields())];
        $unknown = [];

        foreach ($labels as $column => $label) {
            if (! in_array($column, $known, true)) {
                $unknown[] = ['column' => $column, 'label' => $label, 'rows' => count(array_filter($rows, fn (array $row): bool => ($row[$column] ?? '') !== ''))];
            }
        }

        return $unknown;
    }

    /**
     * @param  array<string, string>  $labels  filled with the column names as written, by lower-case name
     * @return array<int, array<string, string>> row number (as in a spreadsheet, the header being row 1) => cells by column name
     */
    private function rows(string $csv, array &$labels = []): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        $header = fgetcsv($stream, 4096, ',', '"', '');
        $written = is_array($header) ? array_map(fn (mixed $cell): string => trim(preg_replace('/\p{Cc}/u', '', (string) $cell) ?? ''), $header) : [];
        $header = array_map(fn (string $cell): string => mb_strtolower($cell), $written);

        foreach (array_count_values(array_filter($header, fn (string $cell): bool => $cell !== '')) as $column => $times) {
            if ($times > 1) {
                fclose($stream);

                throw new ClientAccessRefused("Two columns are named “{$column}”. Rename or delete one, then try again.");
            }
        }

        $labels = array_filter(array_combine($header, $written), fn (string $column): bool => $column !== '', ARRAY_FILTER_USE_KEY);

        if (array_diff(self::REQUIRED, $header) !== []) {
            fclose($stream);

            throw new ClientAccessRefused('The first row must name the columns: name, email, account and (optional) role.');
        }

        $rows = [];
        $number = 1;

        while (($cells = fgetcsv($stream, 4096, ',', '"', '')) !== false) {
            $number++;

            if (implode('', array_map(fn (mixed $cell): string => trim((string) $cell), $cells)) === '') {
                continue; // a blank line
            }

            if (count($rows) >= self::MAX_ROWS) {
                fclose($stream);

                throw new ClientAccessRefused('A file may hold up to '.self::MAX_ROWS.' people. Split it and import it in parts.');
            }

            $row = [];

            foreach ($header as $at => $column) {
                $cell = trim(preg_replace('/\p{Cc}/u', '', (string) ($cells[$at] ?? '')) ?? '');

                // A value under a column with no name would be lost: the file is refused instead.
                if ($column === '' && $cell !== '') {
                    fclose($stream);

                    throw new ClientAccessRefused('Column '.($at + 1).' has values but no name in the first row. Name it or delete it, then try again.');
                }

                $column === '' || $row[$column] = $cell;
            }

            // Cells past the last named column would be lost too.
            if (count($cells) > count($header) && implode('', array_map(fn (mixed $cell): string => trim((string) $cell), array_slice($cells, count($header)))) !== '') {
                fclose($stream);

                throw new ClientAccessRefused("Row {$number} has more cells than the first row has column names. Name every column, then try again.");
            }

            $rows[$number] = $row;
        }

        fclose($stream);

        return $rows;
    }

    /**
     * @param  array<string, string>  $row
     * @param  array<string, int|null>  $accounts
     * @param  Collection<int, ClientRole>  $roles
     * @param  array<string, bool>  $seen
     * @param  bool  $managersOnly  only managers sign in: a row may leave the email empty, for a person with no login
     * @return string|array{0: string, 1: string|null, 2: int, 3: int} the error, or the checked name, email (null: no login), account id and role id
     */
    private function check(array $row, array $accounts, Collection $roles, array $seen, bool $managersOnly = false): string|array
    {
        $valid = Validator::make($row, [
            'name' => ['required', 'string', 'min:2', 'max:255', 'not_regex:/^[=+\-@]/'],
            'email' => [$managersOnly ? 'nullable' : 'required', 'email:rfc', 'max:255'],
            'account' => ['required', 'string'],
        ], [
            'name.not_regex' => 'The name can’t start with = + - or @.',
            'name.required' => 'Enter the person’s name.',
            'email.required' => 'Enter an email address.',
            'email.email' => 'That isn’t a valid email address.',
            'account.required' => 'Enter the account (branch) the person belongs to.',
        ]);

        if ($valid->fails()) {
            return (string) $valid->errors()->first();
        }

        $email = ($row['email'] ?? '') === '' ? null : mb_strtolower($row['email']);

        if ($email !== null && isset($seen[$email])) {
            return 'This email is already in the file above.';
        }

        $key = mb_strtolower($row['account']);

        if (! array_key_exists($key, $accounts)) {
            return 'This account isn’t in this contract.';
        }

        if ($accounts[$key] === null) {
            return 'Two accounts share this name. Use the full path, for example Head office › East.';
        }

        $wanted = $row['role'] ?? '';
        $role = $wanted === '' ? $roles->first() : $roles->first(fn (ClientRole $candidate): bool => mb_strtolower($candidate->name) === mb_strtolower($wanted));

        if ($role === null) {
            return $wanted === '' ? 'This contract has no role to give. Create one first.' : 'This role isn’t in this contract.';
        }

        return [$row['name'], $email, $accounts[$key], (int) $role->getKey()];
    }

    /**
     * The values of the fields people added to Staff details: one extra column for each, named by the field's label. The file may leave
     * a column out, and a cell may be blank. A value that fails its field's type refuses the row, naming the field.
     *
     * @param  array<string, string>  $row
     * @return string|array<string, mixed> the error, or the clean values by field key
     */
    private function extraValues(array $row): string|array
    {
        $given = [];

        foreach ($this->values->fields() as $field) {
            $column = mb_strtolower(trim((string) $field['label']));

            if (! in_array($column, [...self::REQUIRED, ...self::BUILT_IN], true) && array_key_exists($column, $row)) {
                $given[$field['key']] = $row[$column];
            }
        }

        try {
            return $this->values->clean($given);
        } catch (ValidationException $invalid) {
            return (string) collect($invalid->errors())->flatten()->first();
        }
    }

    /**
     * The person's department, job title and employment type, from the columns of those names. Each must be on the contract's Staff details
     * list (StaffDetailLists); a blank cell or a missing column sets nothing.
     *
     * @param  array<string, string>  $row
     * @return string|array<string, string|null> the error, or the values by person column
     */
    private function staffDetails(array $row): string|array
    {
        $given = [];

        // A detail is read from the column of its own name or the name this contract gave it on Structure; a hidden one is not read.
        foreach ($this->details->importNames() as $column => $names) {
            foreach ($names as $name) {
                ($row[$name] ?? '') === '' || $given[$column] ??= $row[$name];
            }
        }

        try {
            return $given === [] ? [] : $this->details->clean($given);
        } catch (ValidationException $invalid) {
            return (string) collect($invalid->errors())->flatten()->first();
        }
    }

    /**
     * Every account of the contract in context, by lower-case name and by full path. A name shared
     * by two accounts maps to null (ambiguous).
     *
     * @return array<string, int|null>
     */
    private function accountsByKey(): array
    {
        $byKey = [];

        foreach (app(AccountTree::class)->paths() as $id => $path) {
            $last = array_slice(explode(' › ', $path), -1)[0];

            foreach (array_unique([mb_strtolower($path), mb_strtolower($last)]) as $key) {
                $byKey[$key] = array_key_exists($key, $byKey) && $byKey[$key] !== $id ? null : $id;
            }
        }

        return $byKey;
    }
}
