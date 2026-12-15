{{-- Contract editor header, Figma B-01: tile, client name with status, internal label and save state, and the actions. --}}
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
<header class="-mb-2 -mt-2 flex flex-wrap items-center gap-4" data-test="editor-header">
    <div class="flex size-11 shrink-0 items-center justify-center rounded-xl text-[15px] font-semibold text-white" style="background: {{ $tile }}" aria-hidden="true">{{ $initials }}</div>
    <div class="flex min-w-0 flex-1 flex-col gap-1">
        <div class="flex flex-wrap items-center gap-2.5">
            <h1 class="text-2xl font-semibold leading-8 tracking-[-0.4px] text-[#0e1726] dark:text-white" data-test="editor-title">{{ $title }}</h1>
            <span class="inline-flex items-center gap-1.5 rounded-full py-0 pl-2 pr-[9px] text-xs font-medium leading-4 {{ $pillBg }} {{ $pillText }}" data-test="editor-status">
                <span class="size-1.5 rounded-full {{ $pillDot }}"></span>{{ $contract->status->label() }}
            </span>
        </div>
        <p class="flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px] leading-[18px] text-[#475467] dark:text-gray-400">
            <span class="inline-flex items-center gap-1" data-test="editor-label"><x-filament::icon icon="heroicon-o-lock-closed" class="size-3.5" />Internal label: {{ $contract->name }} (staff only)</span>
            <span aria-hidden="true">·</span>
            @if ($notSaved > 0)
                <span class="inline-flex items-center gap-1 font-medium text-[#b42323]" data-test="editor-save-state"><x-filament::icon icon="heroicon-o-exclamation-triangle" class="size-3.5" />{{ $notSaved }} {{ $notSaved === 1 ? 'block' : 'blocks' }} not saved</span>
            @else
                <span class="inline-flex items-center gap-1" data-test="editor-save-state"><x-filament::icon icon="heroicon-o-check-circle" class="size-3.5" />{{ $saved ? 'Saved' : 'Nothing saved yet' }} · rule changes save automatically</span>
            @endif
        </p>
    </div>
    <div class="flex flex-wrap items-center gap-2" data-test="editor-actions">
        <x-filament::actions :actions="$actions" />
    </div>
</header>
@include('filament.staff.contract-area.tabs', $area)
</div>
