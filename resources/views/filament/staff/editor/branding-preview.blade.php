{{-- Before and after: the saved sign-in panel beside what Apply branding would save. Colours are strict #RRGGBB; text is escaped. --}}
<div class="flex flex-col gap-3" data-test="branding-preview">
    <div class="grid gap-3 md:grid-cols-2">
        @foreach ([['Before', $saved->primary, $saved->welcomeHeading, $saved->welcomeMessage], ['After', $primary, $heading, $message]] as [$label, $colour, $head, $text])
            <div class="overflow-hidden rounded-xl border border-[#e4e7ec]" data-test="preview-{{ strtolower($label) }}">
                <p class="bg-[#f6f7f9] px-3 py-1.5 text-xs font-medium uppercase tracking-[0.5px] text-[#667085]">{{ $label }}</p>
                <div class="flex flex-col gap-1 px-4 py-5 text-white" style="background: {{ $colour }}">
                    <p class="text-xs opacity-80">{{ $name }}</p>
                    <p class="text-lg font-semibold">{{ $head ?: 'Uniforms for the '.$name.' team' }}</p>
                    <p class="text-sm opacity-90">{{ $text ?: 'Order your staff uniform, see your allowance and track deliveries.' }}</p>
                </div>
            </div>
        @endforeach
    </div>
    @if (($errors['form'] ?? []) !== [])
        <p class="text-[13px] text-[#b42323]" role="alert">{{ $errors['form'][0] }}</p>
    @endif
    @if ($canApply)
        <div class="flex gap-2">
            <x-filament::button type="button" wire:click="applyBranding" :disabled="! $changed" data-test="apply-branding">Apply branding</x-filament::button>
            <x-filament::button type="button" color="gray" wire:click="discardBranding" :disabled="! $changed" data-test="discard-branding">Discard</x-filament::button>
        </div>
    @endif
</div>
