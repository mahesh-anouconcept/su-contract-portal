{{-- The shared header of every contract page: breadcrumb, client tile and name, status, internal label, then the tabs. Text is escaped. --}}
@php
    $tones = [
        'success' => ['bg-[#ecf8ef]', 'text-[#1f7a42]', 'bg-[#2e9e57]'],
        'warning' => ['bg-[#fff7e6]', 'text-[#a15c07]', 'bg-[#d98a0b]'],
        'danger' => ['bg-[#fdecec]', 'text-[#b42323]', 'bg-[#d93d3d]'],
        'gray' => ['bg-[#eef0f3]', 'text-[#344054]', 'bg-[#98a2b3]'],
    ];
    [$pillBg, $pillText, $pillDot] = $tones[$contract->status->color()] ?? $tones['gray'];
@endphp
<div class="flex flex-col gap-3" data-test="contract-area-header">
    <nav aria-label="Breadcrumb" class="flex items-center gap-1.5 text-[13px] leading-[18px] text-[#667085]" data-test="area-breadcrumb">
        <a href="{{ $listUrl }}" class="hover:underline">Contracts</a><span aria-hidden="true">›</span>
        <span>{{ $client }}</span><span aria-hidden="true">›</span><span class="text-[#0e1726] dark:text-white">{{ $section }}</span>
    </nav>
    <div class="flex flex-wrap items-center gap-3.5">
        <div class="flex size-10 shrink-0 items-center justify-center rounded-xl text-sm font-semibold text-white" style="background: {{ $tile }}" aria-hidden="true">{{ $initials }}</div>
        <div class="flex min-w-0 flex-1 flex-wrap items-center gap-x-2.5 gap-y-1">
            <h2 class="text-xl font-semibold leading-7 tracking-[-0.3px] text-[#0e1726] dark:text-white" data-test="area-client">{{ $client }}</h2>
            <span class="inline-flex items-center gap-1.5 rounded-full py-0 pl-2 pr-[9px] text-xs font-medium leading-4 {{ $pillBg }} {{ $pillText }}" data-test="area-status"><span class="size-1.5 rounded-full {{ $pillDot }}"></span>{{ $contract->status->label() }}</span>
            @if ($showLabel)<span class="text-[13px] leading-[18px] text-[#667085]" data-test="area-label">Internal label: {{ $label }}</span>@endif
        </div>
    </div>
    <nav class="flex flex-wrap gap-x-[22px] border-b border-[#e4e7ec] dark:border-white/10" aria-label="Contract sections" data-test="area-tabs">
        @foreach ($tabs as $tab)
            <a href="{{ $tab['url'] }}" data-tab="{{ $tab['key'] }}" @class([
                '-mb-px flex h-10 items-center border-b-2 px-0.5 text-[13px] font-medium leading-[18px] transition',
                'border-[#242256] text-[#0e1726] dark:text-white' => $tab['current'],
                'border-transparent text-[#475467] hover:text-[#0e1726] dark:text-gray-400' => ! $tab['current'],
            ]) @if ($tab['current']) aria-current="page" @endif>{{ $tab['label'] }}</a>
        @endforeach
    </nav>
</div>
