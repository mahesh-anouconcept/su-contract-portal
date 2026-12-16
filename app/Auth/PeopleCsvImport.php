<?php

namespace App\Auth;

use App\ContractEngine\AccountTree;
use App\Models\ClientRole;
use App\Models\Contract;
use App\People\PersonFieldValues;
use App\Support\ContractContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Lunar\Admin\Models\Staff;
use Throwable;

/**
 * Bulk import of a contract's people from a CSV (columns: name, email, account, role, and one for each field added to Staff details, named by its label). Southern
 * Uniforms staff only, and only into a contract they may see. Every row is checked on its own and
 * shows its own error; a good row adds one person through ClientInvitations (the same rules and the
 * same audited models as adding one person; while the contract has no published version the invitation is held and no email goes out), a bad row adds nobody. Limits: 256 KB and 200 rows. An
 * account is matched by its name or its full path inside this contract only, so another contract's
 * accounts are never found. A name that starts like a spreadsheet formula is refused.
 */
final class PeopleCsvImport
{
    public const MAX_BYTES = 262144;

    public const MAX_ROWS = 200;

    private const REQUIRED = ['name', 'email', 'account'];

    public function __construct(private readonly ClientInvitations $invitations, private readonly ContractContext $context, private readonly PersonFieldValues $values) {}

    /**
     * @return array{created: int, invited: int, held: int, errors: list<array{row: int, message: string}>}
     *
     * @throws ClientAccessRefused when the file itself is not usable
     */
    public function import(Contract $contract, string $csv, bool $sendInvitations, Staff $by): array
    {
        $this->invitations->staffWhoMayInvite($by, $contract); // refused before the file is read

        if (strlen($csv) > self::MAX_BYTES) {
            throw new ClientAccessRefused('The file is too big. Keep it under 256 KB.');
        }

        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;

        if (! mb_check_encoding($csv, 'UTF-8')) {
            throw new ClientAccessRefused('Save the file as a CSV in UTF-8 and try again.');
        }

        $rows = $this->rows($csv);

        return $this->context->run($contract, function () use ($contract, $rows, $sendInvitations, $by): array {
            $accounts = $this->accountsByKey();
            $roles = ClientRole::query()->where('level', '<', ClientRole::MAIN_ADMIN_LEVEL)->orderBy('level')->orderBy('id')->get();
            $seen = [];
            $result = ['created' => 0, 'invited' => 0, 'held' => 0, 'errors' => []];

            foreach ($rows as $number => $row) {
                $checked = $this->check($row, $accounts, $roles, $seen);

                if (is_string($checked)) {
                    $result['errors'][] = ['row' => $number, 'message' => $checked];

                    continue;
                }

                $values = $this->extraValues($row);

                if (is_string($values)) {
                    $result['errors'][] = ['row' => $number, 'message' => $values];

                    continue;
                }

                [$name, $email, $accountId, $roleId] = $checked;
                $seen[$email] = true;

                try {
                    $person = $this->invitations->inviteNewByStaff($contract, $name, $email, $accountId, $roleId, $by, $sendInvitations);
                    $values === [] || $this->values->set($person, $values);
                    $result['created']++;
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
     * @return array<int, array<string, string>> row number (as in a spreadsheet, the header being row 1) => cells by column name
     */
    private function rows(string $csv): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $csv);
        rewind($stream);

        $header = fgetcsv($stream, 4096, ',', '"', '');
        $header = is_array($header) ? array_map(fn (mixed $cell): string => mb_strtolower(trim((string) $cell)), $header) : [];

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
                $row[$column] = trim(preg_replace('/\p{Cc}/u', '', (string) ($cells[$at] ?? '')) ?? '');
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
     * @return string|array{0: string, 1: string, 2: int, 3: int} the error, or the checked name, email, account id and role id
     */
    private function check(array $row, array $accounts, Collection $roles, array $seen): string|array
    {
        $valid = Validator::make($row, [
            'name' => ['required', 'string', 'min:2', 'max:255', 'not_regex:/^[=+\-@]/'],
            'email' => ['required', 'email:rfc', 'max:255'],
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

        $email = mb_strtolower($row['email']);

        if (isset($seen[$email])) {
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

            if (! in_array($column, [...self::REQUIRED, 'role'], true) && array_key_exists($column, $row)) {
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
