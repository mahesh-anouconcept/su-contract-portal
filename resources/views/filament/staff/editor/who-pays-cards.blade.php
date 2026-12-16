{{-- Who pays, Figma B-09: one radio card per payer, none chosen until the person picks. Saves to the draft as soon as one is chosen. --}}
<div class="flex flex-col gap-3" data-test="who-pays-cards">
    @foreach ($options as $value => [$title, $text])
        <label @class(['flex cursor-pointer items-start gap-2.5 rounded-xl border px-4 py-3 has-[:checked]:border-[#242256] has-[:checked]:bg-[#f1f1f7]', 'border-[#d92d20]' => ! $chosen, 'border-[#e4e7ec]' => $chosen]) data-option="{{ $value }}">
            <input type="radio" name="payer_model" value="{{ $value }}" wire:model.live="data.who_pays.payer_model" class="mt-1 accent-[#242256]">
            <span class="flex flex-col gap-0.5"><span class="text-sm font-medium leading-5 text-[#0e1726]">{{ $title }}</span><span class="text-[13px] leading-[18px] text-[#475467]">{{ $text }}</span></span>
        </label>
    @endforeach
    @unless ($chosen)
        <p class="flex items-center gap-2 rounded-lg bg-[#fdecec] px-3.5 py-2.5 text-[13px] leading-[18px] text-[#b42318]" data-test="not-chosen-banner"><x-filament::icon icon="heroicon-o-exclamation-triangle" class="size-4 shrink-0" />Choose who pays. Publish stays blocked until you do.</p>
    @endunless
</div>
