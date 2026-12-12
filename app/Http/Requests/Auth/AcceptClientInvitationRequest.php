<?php

namespace App\Http\Requests\Auth;

use App\Auth\TermsAcceptance;
use Illuminate\Validation\Rule;

/** The new password and the terms tick for an invited client person (Figma 27:133). The terms are checked on the server, not only by the box. */
class AcceptClientInvitationRequest extends AcceptInvitationRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [...parent::rules(), 'terms' => ['accepted'], 'terms_version' => ['required', Rule::in([TermsAcceptance::VERSION])]];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['terms_version.in' => 'The terms changed while this page was open. Read them again and tick the box.', 'terms_version.required' => 'The terms changed while this page was open. Read them again and tick the box.', 'terms.accepted' => 'Tick the box to agree to the portal terms and privacy notice.'];
    }
}
