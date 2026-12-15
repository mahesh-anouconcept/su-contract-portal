<div class="flex flex-col gap-2" data-test="branding-intro">
    <div class="flex gap-2.5 rounded-xl bg-[#eef4ff] px-4 py-3 text-sm leading-5 text-[#1849a9]">
        <x-filament::icon icon="heroicon-o-information-circle" class="mt-0.5 size-4 shrink-0" />
        <p>Branding is live data. Nothing is saved until you press Apply branding, and Discard puts the saved branding back.</p>
    </div>
    @if ($firstPublish)
        <p class="flex items-center gap-2 rounded-lg bg-[#fff7e6] px-3.5 py-2.5 text-sm text-[#a15c07]" data-test="branding-held"><x-filament::icon icon="heroicon-o-clock" class="size-4 shrink-0" />Held until first publish. Clients can’t sign in before then, so no one sees this yet.</p>
    @endif
</div>
