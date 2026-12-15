<div class="rounded-xl border border-[#e4e7ec] bg-white p-5 shadow-sm" data-test="branding-link">
    <p class="text-sm font-medium leading-5 text-[#0e1726]">Branding</p>
    <p class="mt-1 text-[13px] leading-[18px] text-[#475467]">Logo, colours and the sign-in page move into this tab in a coming step. Until then, change them on the branding page. What you change there still applies as before.</p>
    @if ($url)
        <x-filament::button tag="a" :href="$url" color="gray" class="mt-3" icon="heroicon-o-swatch">Open branding</x-filament::button>
    @endif
</div>
