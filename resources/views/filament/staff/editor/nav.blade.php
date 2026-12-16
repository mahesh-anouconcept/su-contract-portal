{{-- The nine groups, Figma B-01: number or tick, name, and what is left. --}}
<nav class="w-full shrink-0 lg:w-[270px]" aria-label="Contract groups" data-test="editor-nav">
    <div class="rounded-xl border border-[#e4e7ec] bg-white p-1.5 shadow-sm dark:border-white/10 dark:bg-gray-900">
        <p class="px-3 pb-0.5 pt-2.5 text-[11px] font-semibold uppercase leading-4 tracking-[0.5px] text-[#667085]">Contract groups</p>
        <p class="px-3 pb-2 text-[13px] leading-[18px] text-[#475467] dark:text-gray-400">Click a group to work inside it.</p>
        @foreach ($groups as $group)
            <button type="button" wire:click="goTo('{{ $group['value'] }}')" wire:key="nav-{{ $group['value'] }}" @if ($group['current']) aria-current="page" @endif
                class="flex w-full items-center gap-3 rounded-[10px] border px-3 py-2.5 text-left {{ $group['current'] ? 'border-[#e4e7ec] bg-white shadow-sm' : 'border-transparent hover:bg-[#f6f7f9] dark:hover:bg-white/5' }}"
                data-test="nav-{{ $group['value'] }}" data-state="{{ $group['state'] }}">
                <span @class([
                    'flex size-[26px] shrink-0 items-center justify-center rounded-full text-xs font-medium leading-4',
                    'border-[1.5px] border-[#242256] bg-white text-[#242256]' => $group['current'],
                    'bg-[#242256] text-white' => ! $group['current'] && $group['state'] === 'done',
                    'bg-[#e8e9f2] text-[#242256]' => ! $group['current'] && $group['state'] === 'defaults',
                    'bg-[#fff7e6] text-[#a15c07]' => ! $group['current'] && $group['state'] === 'needs_work',
                    'border border-[#d0d5dd] text-[#667085]' => ! $group['current'] && in_array($group['state'], ['not_started', 'in_progress'], true),
                ])>
                    @if ($group['current'] || in_array($group['state'], ['not_started', 'in_progress'], true))
                        {{ $group['number'] }}
                    @elseif (in_array($group['state'], ['done', 'defaults'], true))
                        <x-filament::icon icon="heroicon-m-check" class="size-3.5" />
                    @else
                        <x-filament::icon icon="heroicon-o-exclamation-triangle" class="size-3.5" />
                    @endif
                </span>
                <span class="flex min-w-0 flex-col">
                    <span class="text-sm font-medium leading-5 text-[#0e1726] dark:text-white">{{ $group['label'] }}</span>
                    <span @class(['break-words text-xs leading-4', 'text-[#a15c07]' => $group['state'] === 'needs_work', 'text-[#667085]' => $group['state'] !== 'needs_work']) data-test="nav-summary-{{ $group['value'] }}">{{ $group['summary'] }}</span>
                </span>
            </button>
        @endforeach
        <div class="mx-3 my-1.5 border-t border-[#e4e7ec]"></div>
        <button type="button" wire:click="goTo('review')" @if ($review['current']) aria-current="page" @endif
            class="flex w-full items-center gap-3 rounded-[10px] border px-3 py-2.5 text-left {{ $review['current'] ? 'border-[#e4e7ec] bg-white shadow-sm' : 'border-transparent hover:bg-[#f6f7f9]' }}" data-test="nav-review">
            <span class="flex size-[26px] shrink-0 items-center justify-center rounded-full border border-[#d0d5dd] text-[#667085]"><x-filament::icon icon="heroicon-m-check" class="size-3.5" /></span>
            <span class="flex min-w-0 flex-col">
                <span class="text-sm font-medium leading-5 text-[#0e1726] dark:text-white">Review and publish</span>
                <span class="truncate text-xs leading-4 text-[#667085]">{{ $review['summary'] }}</span>
            </span>
        </button>
        <div class="flex flex-col gap-2 px-3 pb-3 pt-3 text-xs leading-4 text-[#475467]" data-test="nav-legend">
            <p class="flex items-center gap-2"><x-filament::badge color="primary" icon="heroicon-m-square-3-stack-3d" size="sm">On publish</x-filament::badge>saved to the draft</p>
            <p class="flex items-center gap-2"><x-filament::badge color="success" icon="heroicon-m-bolt" size="sm">Applies now</x-filament::badge>takes effect on Apply</p>
        </div>
    </div>
</nav>
