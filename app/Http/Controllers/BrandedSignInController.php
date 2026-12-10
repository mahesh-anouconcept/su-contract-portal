<?php

namespace App\Http\Controllers;

use App\Auth\PanelAccess;
use App\Branding\ContractBrand;
use App\Branding\SignInBrand;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The branded client sign-in address and its logo. Both need a valid signature and the contract's
 * current entry key. Anything else (unsigned, tampered, old key, unknown key, closed contract) is
 * treated like any wrong address: the plain Southern Uniforms sign-in page, or a 404 for the logo.
 * Neither sets ContractContext.
 */
final class BrandedSignInController extends Controller
{
    public function __construct(private readonly SignInBrand $signIn) {}

    public function show(Request $request, string $entryKey): RedirectResponse
    {
        $contract = $request->hasValidSignature() ? $this->signIn->contractForKey($entryKey) : null;

        $contract === null ? $this->signIn->forget() : $this->signIn->enter($contract);

        return redirect()->to((string) filament()->getPanel(PanelAccess::CLIENT_PANEL)->getLoginUrl());
    }

    public function logo(Request $request, string $entryKey): Response
    {
        $contract = $request->hasValidSignature() ? $this->signIn->contractForKey($entryKey) : null;
        $png = $contract === null ? null : ContractBrand::for($contract)->logoContents();
        abort_if($png === null, 404);

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="logo.png"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cache-Control' => 'private, max-age=300',
        ]);
    }
}
