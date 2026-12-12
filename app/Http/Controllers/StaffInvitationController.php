<?php

namespace App\Http\Controllers;

use App\Auth\StaffInvitations;
use App\Http\Requests\Auth\AcceptInvitationRequest;
use App\Models\StaffInvitation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;

/**
 * Guest pages for a staff invitation link. A used, revoked, tampered or unknown link always gets
 * the same "not valid" page, so the page reveals nothing about other people's links.
 */
class StaffInvitationController extends Controller
{
    public function __construct(private readonly StaffInvitations $invitations) {}

    public function show(Request $request, string $token): Response
    {
        $invitation = $this->currentFor($request, $token);

        if ($invitation === null) {
            return $this->invalid();
        }

        if ($invitation->hasExpired()) {
            return $this->expired($token);
        }

        return response()->view('invitations.accept', ['expiresAt' => $invitation->expires_at]);
    }

    public function accept(Request $request, string $token): Response|RedirectResponse
    {
        $invitation = $this->currentFor($request, $token);

        if ($invitation === null) {
            return $this->invalid();
        }

        if ($invitation->hasExpired()) {
            return $this->expired($token);
        }

        // Validated only once the link is known to be good, so a bad link never sees field errors.
        $password = app(AcceptInvitationRequest::class)->validated('password');

        if (! $this->invitations->accept($token, $password)) {
            return $this->invalid();
        }

        return redirect()->to((string) filament()->getPanel('lunar')->getLoginUrl())
            ->with('status', 'Your password is set. Sign in to set up your authenticator app.');
    }

    public function resend(Request $request, string $token): Response
    {
        if (! $request->hasValidSignature() || ! $this->invitations->resend($token)) {
            return $this->invalid();
        }

        return response()->view('invitations.resent');
    }

    private function currentFor(Request $request, string $token): ?StaffInvitation
    {
        return $request->hasValidSignature() ? $this->invitations->current($token) : null;
    }

    private function expired(string $token): Response
    {
        return response()->view('invitations.expired', [
            'resendUrl' => URL::signedRoute('staff-invitation.resend', ['token' => $token]),
        ]);
    }

    private function invalid(): Response
    {
        return response()->view('invitations.invalid', status: 404);
    }
}
