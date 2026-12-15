{{-- The shared contract tabs; the current one is marked. --}}
<nav class="flex flex-wrap gap-x-[22px] border-b border-[#e4e7ec] dark:border-white/10" aria-label="Contract sections" data-test="area-tabs">
    @foreach ($tabs as $tab)
        <a href="{{ $tab['url'] }}" data-tab="{{ $tab['key'] }}" @class([
            '-mb-px flex h-10 items-center border-b-2 px-0.5 text-[13px] font-medium leading-[18px] transition',
            'border-[#242256] text-[#0e1726] dark:text-white' => $tab['current'],
            'border-transparent text-[#475467] hover:text-[#0e1726] dark:text-gray-400' => ! $tab['current'],
        ]) @if ($tab['current']) aria-current="page" @endif>{{ $tab['label'] }}@if ($tab['count'] !== null)<span class="ml-1.5 rounded-full bg-[#f2f4f7] px-2 py-0.5 text-xs font-medium text-[#475467]" data-test="tab-count">{{ number_format($tab['count']) }}</span>@endif</a>
    @endforeach
</nav>
@if (! empty($subTabs))
    @include('filament.staff.contract-area.subtabs', ['subTabs' => $subTabs])
@endif
