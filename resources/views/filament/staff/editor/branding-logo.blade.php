<div class="flex flex-col gap-2 text-sm" data-test="branding-logo">
    <label class="font-medium text-[#0e1726]" for="brand-logo">Logo</label>
    <input id="brand-logo" type="file" wire:model="logo" accept="image/png,image/jpeg,image/webp" @disabled(! $canApply) class="block w-full text-sm text-[#475467] file:mr-3 file:rounded-lg file:border file:border-[#e4e7ec] file:bg-white file:px-3 file:py-1.5 file:text-sm file:font-medium">
    <p class="text-xs leading-4 text-[#667085]">PNG, JPG or WebP. 400 pixels wide or more looks best.</p>
    @if ($logoName)<p class="text-xs text-[#344054]" data-test="logo-chosen">Chosen: {{ $logoName }} (applies when you press Apply branding)</p>@endif
    @if ($hasLogo)
        <label class="flex items-center gap-2 text-[13px] text-[#344054]"><input type="checkbox" wire:model.live="data.brand.remove_logo" @disabled(! $canApply)> Remove the current logo</label>
    @endif
    @if ($ratio !== null)
        <p @class(['text-[13px] leading-[18px]', 'text-[#1f7a42]' => $passes, 'text-[#b42323]' => ! $passes]) data-test="contrast">Contrast with white text: {{ number_format($ratio, 1) }}:1. {{ $passes ? 'Easy to read.' : 'Too low. Choose a darker colour (at least 4.5:1).' }}</p>
    @endif
    @foreach ($errors as $field => $messages)
        @foreach ($messages as $message)<p class="text-[13px] leading-[18px] text-[#b42323]" role="alert" data-test="brand-error">{{ $message }}</p>@endforeach
    @endforeach
</div>
