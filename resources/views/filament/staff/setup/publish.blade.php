{{-- Publish step: the pre-publish check (each problem links to the step that fixes it) and the invitations that will be sent. --}}
@php($card = 'rounded-xl border border-[#e4e7ec] bg-white dark:border-white/10 dark:bg-gray-900')
<div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_360px]" data-test="setup-publish">
    <div class="{{ $card }} flex flex-col gap-3 p-6">
        <h2 class="text-lg font-semibold leading-[26px] tracking-[-0.2px] text-[#0e1726] dark:text-white">Check before you publish</h2>
        @if ($overview['problems'] === [])
            <p class="flex items-center gap-2 text-[13px] font-medium leading-[18px] text-[#1f7a42]"><x-filament::icon icon="heroicon-m-check-circle" class="size-4" />Everything is ready. Use “Review and publish” at the top.</p>
        @else
            <p class="text-[13px] leading-[18px] text-[#475467]">{{ count($overview['problems']) }} {{ count($overview['problems']) === 1 ? 'thing needs' : 'things need' }} fixing first. Each one opens the step that fixes it.</p>
            <ul class="divide-y divide-[#eef0f3] rounded-lg border border-[#eef0f3]" data-test="setup-problems">
                @foreach ($overview['problems'] as $problem)
                    <li class="flex items-center gap-3 px-4 py-2.5 text-[13px] leading-[18px]">
                        <x-filament::icon icon="heroicon-m-exclamation-triangle" class="size-4 shrink-0 text-[#d98a0b]" />
                        <span class="flex-1 text-[#0e1726] dark:text-white">{{ $problem['label'] }}</span>
                        <a href="{{ $stepUrls[$problem['step']] }}" wire:navigate class="flex h-[30px] items-center rounded-md border border-[#d0d5dd] bg-white px-2.5 text-[13px] font-medium text-[#0e1726] hover:bg-[#f6f7f9]">Fix</a>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
    <div class="{{ $card }} flex flex-col gap-3 p-5">
        <h2 class="text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">Invites ready to send</h2>
        @forelse ($overview['held'] as $held)
            <div class="flex items-center gap-2.5"><span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-[#eeeef8] text-[13px] font-medium text-[#302d73]">{{ $held['initials'] }}</span><span class="min-w-0 flex-1 truncate text-[13px] font-medium text-[#0e1726] dark:text-white">{{ $held['name'] }} <span class="text-[#667085]">· {{ $held['role'] }}</span></span><span class="text-xs font-medium text-[#667085]">Sends on publish</span></div>
        @empty
            <p class="text-[13px] leading-[18px] text-[#667085]">No invitations are held.</p>
        @endforelse
    </div>
</div>
