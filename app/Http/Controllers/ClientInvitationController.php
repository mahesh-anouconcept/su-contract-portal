<?php

namespace App\Http\Controllers;

use App\Auth\ClientInvitations;
use App\Auth\PanelAccess;
use App\Auth\TermsAcceptance;
use App\Enums\ContractStatus;
use App\Http\Requests\Auth\AcceptClientInvitationRequest;
use App\Models\Contract;
use App\Models\Membership;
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
        return $this->inContract($request, $contract, function () use ($token): ?Response {
            $invitation = $this->invitations->current($token);

            return match (true) {
                $invitation === null => null,
                $invitation->hasExpired() => $this->expired($invitation, $token),
                default => response()->view('invitations.accept', $this->acceptPage($invitation)),
            };
        });
    }

    public function accept(Request $request, int $contract, string $token): Response|RedirectResponse
    {
        return $this->inContract($request, $contract, function () use ($token): Response|RedirectResponse|null {
            $invitation = $this->invitations->current($token);

            if ($invitation === null) {
                return null;
            }

            if ($invitation->hasExpired()) {
                return $this->expired($invitation, $token);
            }

            $password = app(AcceptClientInvitationRequest::class)->validated('password');

            if (! $this->invitations->accept($token, $password)) {
                return null;
            }

            return redirect()->to((string) filament()->getPanel(PanelAccess::CLIENT_PANEL)->getLoginUrl())
                ->with('status', 'Your password is set. Sign in to set up your authenticator app.');
        });
    }

    public function resend(Request $request, int $contract, string $token): Response
    {
        return $this->inContract($request, $contract, fn (): ?Response => $this->invitations->resendExpired($token)
            ? response()->view('invitations.resent')
            : null);
    }

    /**
     * Runs the callback inside the link's contract. A null result, a bad signature or an unusable contract
     * all render "not valid" after the context is cleared, so that page never carries a contract's brand.
     *
     * @param  Closure(): (Response|RedirectResponse|null)  $callback
     */
    private function inContract(Request $request, int $contractId, Closure $callback): Response|RedirectResponse
    {
        $contract = $request->hasValidSignature() ? Contract::query()->find($contractId) : null;
        $usable = $contract !== null && ! in_array($contract->status, [ContractStatus::Ended, ContractStatus::Archived], true);

        return ($usable ? $this->context->run($contract, $callback) : null) ?? $this->invalid();
    }

    /**
     * What the set-up page shows: when it runs, the invitee's own email (read-only) and who invited
     * them, for a link that is current, released and not expired. All of it is read inside the link's contract.
     *
     * @return array<string, mixed>
     */
    private function acceptPage(UserInvitation $invitation): array
    {
        $person = Membership::query()->with(['user', 'role', 'account'])->find($invitation->membership_id);
        $by = $invitation->getAttribute('created_by_membership_id') === null ? null : Membership::query()->with('user')->find($invitation->getAttribute('created_by_membership_id'));
        $inviter = $by?->user->name ?? ($invitation->getAttribute('created_by_staff_id') === null ? null : 'Southern Uniforms');
        $role = $person === null ? null : ($person->is_main_admin ? 'Main admin' : $person->role?->name);
        $account = $person?->account?->name;
        $as = $role === null ? '' : ' as '.$role.($account === null ? '' : ' for '.$account);

        return [
            'client' => true,
            'expiresAt' => $invitation->expires_at,
            'termsVersion' => TermsAcceptance::VERSION,
            'email' => $person?->user?->email,
            'inviter' => $inviter === null ? null : [
                'initials' => collect(preg_split('/\s+/', trim($inviter)) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_strtoupper(mb_substr($word, 0, 1)))->implode(''),
                'text' => $inviter.' invited you'.$as.'.',
            ],
        ];
    }

    private function expired(UserInvitation $invitation, string $token): Response
    {
        return response()->view('invitations.expired', [
            'client' => true,
            'resendUrl' => URL::signedRoute('client-invitation.resend', ['contract' => $invitation->contract_id, 'token' => $token]),
        ]);
    }

    private function invalid(): Response
    {
        return response()->view('invitations.invalid', status: 404);
    }
}
