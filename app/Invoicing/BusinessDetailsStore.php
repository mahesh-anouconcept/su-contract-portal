<?php

namespace App\Invoicing;

use App\Allowances\StaffActor;
use App\Models\BusinessDetails;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Lunar\Admin\Models\Staff;

/**
 * Sets Southern Uniforms' own details that print on every tax invoice. The super admin, or a person
 * holding `Update:BusinessDetails`, may change them (checked again here, with MFA). The ABN must
 * pass the ABN checksum. A sent invoice keeps the copy it was sent with, so a change never alters it.
 */
final class BusinessDetailsStore
{
    public const PERMISSION = 'Update:BusinessDetails';

    /**
     * @param  array<string, mixed>  $data
     */
    public function save(array $data, Staff $by): BusinessDetails
    {
        return DB::transaction(function () use ($data, $by): BusinessDetails {
            StaffActor::assert($by, self::PERMISSION);

            $clean = Validator::make([...$data, 'abn' => preg_replace('/\s+/', '', (string) ($data['abn'] ?? ''))], [
                'legal_name' => ['required', 'string', 'min:2', 'max:150'],
                'abn' => ['required', 'digits:11', fn (string $attribute, mixed $value, \Closure $fail) => self::validAbn((string) $value) ?: $fail('That ABN doesn’t pass the ABN check. Check the number.')],
                'address' => ['required', 'string', 'max:300'],
                'email' => ['required', 'email:rfc', 'max:150'],
                'phone' => ['nullable', 'string', 'max:30', 'regex:/^[0-9 +()-]+$/'],
                'payment_details' => ['nullable', 'string', 'max:500'],
            ])->validate();

            $row = BusinessDetails::query()->lockForUpdate()->first() ?? new BusinessDetails;
            $row->forceFill([
                'legal_name' => trim($clean['legal_name']), 'abn' => $clean['abn'], 'address' => trim($clean['address']), 'email' => $clean['email'],
                'phone' => $clean['phone'] ?? null, 'payment_details' => $clean['payment_details'] ?? null,
            ])->save();

            return $row;
        });
    }

    /** The ABN checksum: take 1 from the first digit, weight the 11 digits, and the sum divides by 89. */
    public static function validAbn(string $abn): bool
    {
        if (preg_match('/^\d{11}$/', $abn) !== 1) {
            return false;
        }

        $weights = [10, 1, 3, 5, 7, 9, 11, 13, 15, 17, 19];
        $sum = 0;

        foreach (str_split($abn) as $i => $digit) {
            $sum += ((int) $digit - ($i === 0 ? 1 : 0)) * $weights[$i];
        }

        return $sum % 89 === 0;
    }
}
