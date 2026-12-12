<?php

namespace App\Http\Requests\Auth;

/** The new password and the terms tick for an invited client person (Figma 27:133). The terms are checked on the server, not only by the box. */
class AcceptClientInvitationRequest extends AcceptInvitationRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [...parent::rules(), 'terms' => ['accepted']];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['terms.accepted' => 'Tick the box to agree to the portal terms and privacy notice.'];
    }
}
