{{-- Terms of use. Plain text only. The wording is a draft for the owner's legal review before launch. --}}
<div class="sf">
    <section class="sf-card sf-prose" aria-label="Terms of use">
        @include('filament.client.terms-text')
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
