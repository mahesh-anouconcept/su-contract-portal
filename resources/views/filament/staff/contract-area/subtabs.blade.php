{{-- The sub-tabs of a section; the current page is marked. --}}
<nav class="flex flex-wrap gap-1.5" aria-label="Section pages" data-test="area-subtabs">
    @foreach ($subTabs as $sub)
        <a href="{{ $sub['url'] }}" @class([
            'rounded-lg px-3 py-1.5 text-[13px] font-medium leading-[18px]',
            'bg-[#eef0f3] text-[#0e1726]' => $sub['current'],
            'text-[#475467] hover:bg-[#f6f7f9]' => ! $sub['current'],
        ]) @if ($sub['current']) aria-current="page" @endif>{{ $sub['label'] }}</a>
    @endforeach
</nav>
