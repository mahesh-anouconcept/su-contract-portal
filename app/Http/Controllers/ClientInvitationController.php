<?php

namespace App\Http\Controllers;

use App\Auth\ClientInvitations;
use App\Auth\PanelAccess;
use App\Enums\ContractStatus;
use App\Http\Requests\Auth\AcceptInvitationRequest;
use App\Models\Contract;
use App\Models\UserInvitation;
use App\Support\ContractContext;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Client invitation links (guests). The signature covers the contract and the token, so the
 * request runs inside that contract only. A bad, tampered, used or revoked link gets one
 * "not valid" page.
 */
class ClientInvitationController extends Controller
{
    public function __construct(
        private readonly ClientInvitations $invitations,
        private readonly ContractContext $context,
    ) {}

    public function show(Request $request, int $contract, string $token): Response
    {
        return $this->inContract($request, $contract, function () use ($token): Response {
            $invitation = $this->invitations->current($token);

            return match (true) {
                $invitation === null => $this->invalid(),
                $invitation->hasExpired() => $this->expired($invitation, $token),
                default => response()->view('invitations.accept', ['expiresAt' => $invitation->expires_at]),
            };
        });
    }

    public function accept(Request $request, int $contract, string $token): Response|RedirectResponse
    {
        return $this->inContract($request, $contract, function () use ($token): Response|RedirectResponse {
            $invitation = $this->invitations->current($token);

            if ($invitation === null) {
                return $this->invalid();
            }

            if ($invitation->hasExpired()) {
                return $this->expired($invitation, $token);
            }

            $password = app(AcceptInvitationRequest::class)->validated('password');

            if (! $this->invitations->accept($token, $password)) {
                return $this->invalid();
            }

            return redirect()->to((string) filament()->getPanel(PanelAccess::CLIENT_PANEL)->getLoginUrl())
                ->with('status', 'Your password is set. Sign in to set up your authenticator app.');
        });
    }

    public function resend(Request $request, int $contract, string $token): Response
    {
        return $this->inContract($request, $contract, fn (): Response => $this->invitations->resendExpired($token)
            ? response()->view('invitations.resent')
            : $this->invalid());
    }

    /** @param Closure(): (Response|RedirectResponse) $callback */
    private function inContract(Request $request, int $contractId, Closure $callback): Response|RedirectResponse
    {
        $contract = $request->hasValidSignature() ? Contract::query()->find($contractId) : null;
        $usable = $contract !== null && ! in_array($contract->status, [ContractStatus::Ended, ContractStatus::Archived], true);

        return $usable ? $this->context->run($contract, $callback) : $this->invalid();
    }

    private function expired(UserInvitation $invitation, string $token): Response
    {
        return response()->view('invitations.expired', [
            'resendUrl' => URL::signedRoute('client-invitation.resend', ['contract' => $invitation->contract_id, 'token' => $token]),
        ]);
    }

    private function invalid(): Response
    {
        return response()->view('invitations.invalid', status: 404);
    }
}
