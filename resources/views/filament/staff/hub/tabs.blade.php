{{-- Hub tabs, Figma 16:260: 22 px apart, 40 px high, 13/18 medium, 2 px navy underline, counts in 18 px pills. --}}
<nav class="-mb-1 mt-1 flex flex-wrap gap-x-[22px] border-b border-[#e4e7ec] dark:border-white/10" aria-label="Contract hub" data-test="hub-tabs">
    @foreach ($tabs as $key => $tab)
        <button
            type="button"
            wire:click="setTab('{{ $key }}')"
            data-tab="{{ $key }}"
            @class([
                '-mb-px flex h-10 items-center gap-1.5 border-b-2 px-0.5 text-[13px] font-medium leading-[18px] transition',
                'border-[#242256] text-[#0e1726] dark:text-white' => $active === $key,
                'border-transparent text-[#475467] hover:text-[#0e1726] dark:text-gray-400' => $active !== $key,
            ])
            @if ($active === $key) aria-current="page" @endif
        >
            {{ $tab['label'] }}
            @if (isset($counts[$key]))
                <span @class([
                    'flex h-[18px] items-center justify-center rounded-full px-1.5 text-xs font-medium leading-4',
                    'bg-[#242256] text-white' => $active === $key,
                    'bg-[#eef0f3] text-[#475467]' => $active !== $key,
                ])>{{ number_format($counts[$key]) }}</span>
            @endif
        </button>
    @endforeach
</nav>
