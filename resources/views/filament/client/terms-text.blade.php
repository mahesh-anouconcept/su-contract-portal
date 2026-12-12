{{-- The words of the terms of use. Shared by the signed-in terms page and the invitation page. Plain text only. Draft for the owner's legal review. --}}
<h3>Using this portal</h3>
<p>This portal lets you order uniforms under your employer’s contract with Southern Uniforms. Use it only for your own orders, or for people you are allowed to order for.</p>
<h3>Your account</h3>
<p>Keep your password and your authenticator app to yourself. Tell us at once if you think someone else has used your account.</p>
<h3>Orders and payment</h3>
<p>Prices include GST. Your allowance covers the items your contract names. You pay for anything else by card, if your contract allows it. Some orders need approval before they are sent.</p>
<h3>Your information</h3>
<p>
    We keep the details we need to run your orders.
    @if (! empty($privacyUrl))
        <a href="{{ $privacyUrl }}" class="underline">Read the privacy notice</a> to see what we keep, why, and who can see it.
    @else
        The privacy notice below says what we keep, why, and who can see it.
    @endif
</p>
