<?php

namespace App\Auth;

use App\Models\User;

/**
 * Whether a client person has accepted the current terms of use and privacy notice, and recording
 * that they do. Acceptance is per person and per version: bumping VERSION asks everyone again at
 * their next sign-in. The update goes through the audited user model, so it is in the audit trail
 * with the version and the time.
 */
final class TermsAcceptance
{
    /** Change this when the terms or the privacy notice change in a way people must agree to again. */
    public const VERSION = '2026-12';

    public function hasAccepted(User $user): bool
    {
        return $user->getAttribute('terms_accepted_at') !== null && $user->getAttribute('terms_version') === self::VERSION;
    }

    public function accept(User $user): void
    {
        ActingOnBehalf::refuseWhileActing('Accepting the terms for a person');

        $user->forceFill(['terms_accepted_at' => now(), 'terms_version' => self::VERSION])->save();
    }
}
