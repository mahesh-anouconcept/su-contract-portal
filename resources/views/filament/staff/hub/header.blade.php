{{-- Contract hub header, Figma 16:3: 52 px tile, 24/32 title with status pill, 13/18 facts, actions on the right. --}}
@php
    $tones = [
        'success' => ['bg-[#ecf8ef]', 'text-[#1f7a42]', 'bg-[#2e9e57]'],
        'warning' => ['bg-[#fff7e6]', 'text-[#a15c07]', 'bg-[#d98a0b]'],
        'danger' => ['bg-[#fdecec]', 'text-[#b42323]', 'bg-[#d93d3d]'],
        'gray' => ['bg-[#eef0f3]', 'text-[#344054]', 'bg-[#98a2b3]'],
    ];
    [$pillBg, $pillText, $pillDot] = $tones[$contract->status->color()] ?? $tones['gray'];
@endphp
<div class="flex flex-col gap-3">
@include('filament.staff.contract-area.breadcrumb', $area)
<header class="-mb-3.5 -mt-2 flex flex-wrap items-center gap-4" data-test="hub-header">
    <div class="flex size-[52px] shrink-0 items-center justify-center rounded-xl text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-white" style="background: {{ $tile }}" aria-hidden="true">{{ $initials }}</div>
    <div class="flex min-w-0 flex-1 flex-col gap-1">
        <div class="flex flex-wrap items-center gap-2.5">
            <h1 class="text-2xl font-semibold leading-8 tracking-[-0.4px] text-[#0e1726] dark:text-white">{{ $contract->name }}</h1>
            <span class="inline-flex items-center gap-1.5 rounded-full py-0 pl-2 pr-[9px] text-xs font-medium leading-4 {{ $pillBg }} {{ $pillText }}" data-test="hub-status">
                <span class="size-1.5 rounded-full {{ $pillDot }}"></span>{{ $contract->status->label() }}
            </span>
        </div>
        <p class="text-[13px] leading-[18px] text-[#475467] dark:text-gray-400">{{ $facts }}</p>
    </div>
    <div class="flex flex-wrap items-center gap-2" data-test="hub-actions">
        <x-filament::actions :actions="$actions" />
    </div>
</header>
@include('filament.staff.contract-area.tabs', $area)
</div>
