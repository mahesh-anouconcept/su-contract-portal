<?php

namespace App\ContractEngine;

use App\Enums\AustralianState;
use App\Models\Account;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Lunar\Admin\Models\Staff;

/**
 * Southern Uniforms staff set a branch's, site's or sub-agent's delivery address, and whether
 * the account is a sub-agent. Leaving every address field empty removes the address. Orders keep
 * their own copy, so changing an address never changes a past order.
 */
final class AccountAddresses
{
    public const PERMISSION = 'Update:Account';

    /**
     * @param  array<mixed>  $input  the address fields (Account::ADDRESS_FIELDS) and is_sub_agent
     */
    public function save(Account $account, array $input, Staff $by): Account
    {
        $valid = self::validate($input);

        return DB::transaction(function () use ($account, $valid, $by): Account {
            StaffActor::require($by, self::PERMISSION);
            $locked = Account::query()->whereKey($account->getKey())->lockForWrite()->firstOrFail();
            $locked->forceFill($valid)->save();

            return $locked;
        });
    }

    /** Switches "people can sign in under it" off (a sub-agent) or on, leaving the address as it is. */
    public function setSubAgent(Account $account, bool $isSubAgent, Staff $by): Account
    {
        return DB::transaction(function () use ($account, $isSubAgent, $by): Account {
            StaffActor::require($by, self::PERMISSION);
            $locked = Account::query()->whereKey($account->getKey())->lockForWrite()->firstOrFail();
            $locked->forceFill(['is_sub_agent' => $isSubAgent])->save();

            return $locked;
        });
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        $required = 'required_with:address_recipient,address_line_one,address_line_two,address_suburb,address_state,address_postcode,address_phone,address_instructions';

        return [
            'is_sub_agent' => ['boolean'],
            'address_recipient' => ['nullable', $required, 'string', 'max:100'],
            'address_line_one' => ['nullable', $required, 'string', 'max:100'],
            'address_line_two' => ['nullable', 'string', 'max:100'],
            'address_suburb' => ['nullable', $required, 'string', 'max:60'],
            'address_state' => ['nullable', $required, Rule::enum(AustralianState::class)],
            'address_postcode' => ['nullable', $required, 'regex:/^\d{4}$/'],
            'address_phone' => ['nullable', 'string', 'max:20', 'regex:/^[0-9 +()-]+$/'],
            'address_instructions' => ['nullable', 'string', 'max:200'],
        ];
    }

    /**
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     */
    private static function validate(array $input): array
    {
        $plain = array_map(fn (mixed $value): mixed => is_string($value) ? (ContractSnapshot::plain($value) ?: null) : $value, $input);

        $valid = Validator::make($plain, self::rules())
            ->after(function ($validator) use ($plain): void {
                $state = AustralianState::tryFrom((string) ($plain['address_state'] ?? ''));

                if ($state !== null && ! $state->hasPostcode((string) ($plain['address_postcode'] ?? ''))) {
                    $validator->errors()->add('address_postcode', 'This postcode isn’t in '.$state->label().'.');
                }
            })
            ->validate();

        $fields = ['is_sub_agent' => (bool) ($valid['is_sub_agent'] ?? false)];

        foreach (Account::ADDRESS_FIELDS as $field) {
            $fields[$field] = $valid[$field] ?? null;
        }

        return $fields;
    }
}
