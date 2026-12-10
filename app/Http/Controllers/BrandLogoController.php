<?php

namespace App\Http\Controllers;

use App\Branding\ContractBrand;
use App\Support\ContractContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * The signed-in person's own contract logo, as an image and nothing else. There is no contract
 * in the address: the contract comes from the person's membership (ClientPanelAccess), so no one
 * can ask for another contract's logo.
 */
final class BrandLogoController extends Controller
{
    public function __invoke(ContractContext $context): Response
    {
        $png = ContractBrand::for($context->contract())->logoContents();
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
