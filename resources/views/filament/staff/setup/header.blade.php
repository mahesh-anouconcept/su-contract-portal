{{-- Guided set-up header, Figma 14:2: 44 px tile, 24/32 title with a Draft pill, the reassurance line, actions on the right. --}}
<header class="-mb-3.5 -mt-2 flex flex-wrap items-center gap-4" data-test="setup-header">
    <div class="flex size-11 shrink-0 items-center justify-center rounded-[10px] text-sm font-medium leading-5 text-white" style="background: {{ $tile }}" aria-hidden="true">{{ $initials }}</div>
    <div class="flex min-w-0 flex-1 flex-col gap-0.5">
        <div class="flex flex-wrap items-center gap-2.5">
            <h1 class="text-2xl font-semibold leading-8 tracking-[-0.4px] text-[#0e1726] dark:text-white">Set up {{ $contract->name }}</h1>
            <span class="inline-flex items-center gap-1.5 rounded-full bg-[#eef0f3] py-0 pl-2 pr-[9px] text-xs font-medium leading-4 text-[#344054]"><span class="size-1.5 rounded-full bg-[#98a2b3]"></span>{{ $contract->status->label() }}</span>
        </div>
        <p class="text-[13px] leading-[18px] text-[#475467] dark:text-gray-400">Not live yet. Nothing is sent to anyone until you publish. Saved automatically · {{ $saved }}</p>
    </div>
    <div class="flex flex-wrap items-center gap-2" data-test="setup-actions">
        <x-filament::actions :actions="$actions" />
    </div>
</header>
