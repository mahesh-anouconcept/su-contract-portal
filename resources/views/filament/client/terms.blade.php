{{-- Terms of use. Plain text only. The wording is a draft for the owner's legal review before launch. --}}
<div class="sf">
    <section class="sf-card sf-prose" aria-label="Terms of use">
        <h3>Using this portal</h3>
        <p>This portal lets you order uniforms under your employer’s contract with Southern Uniforms. Use it only for your own orders, or for people you are allowed to order for.</p>
        <h3>Your account</h3>
        <p>Keep your password and your authenticator app to yourself. Tell us at once if you think someone else has used your account.</p>
        <h3>Orders and payment</h3>
        <p>Prices include GST. Your allowance covers the items your contract names. You pay for anything else by card, if your contract allows it. Some orders need approval before they are sent.</p>
        <h3>Your information</h3>
        <p>We keep the details we need to run your orders. <a href="{{ $privacyUrl }}" class="underline">Read the privacy notice</a> to see what we keep, why, and who can see it.</p>
        <p class="sf-muted">Version {{ $version }}</p>
    </section>
    @if ($accepted)
        <div class="sf-banner sf-banner--ok" role="status">You have accepted these terms.</div>
    @else
        <div>
            <button type="button" class="sf-btn" wire:click="accept" wire:loading.attr="disabled">I accept the terms of use and the privacy notice</button>
        </div>
    @endif
</div>
