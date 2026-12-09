<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

/**
 * The new password for an invited staff member. The link itself (signature, token, expiry) is
 * checked by the controller before this request is validated.
 */
class AcceptInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // a guest holding a valid link; the invitation service decides
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
        ];
    }
}
