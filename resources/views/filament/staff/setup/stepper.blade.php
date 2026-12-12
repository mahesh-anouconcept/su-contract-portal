{{-- Stepper, Figma 14:253: six steps on a muted rail; the open one is a white card. The status line is counted from real data. --}}
<nav class="flex gap-2 rounded-xl bg-[#eef0f3] p-1.5 dark:bg-white/5" aria-label="Set-up steps" data-test="setup-stepper">
    @php($number = 0)
    @php($firstCurrent = collect($steps)->filter(fn ($step) => $step['state'] === 'current')->keys()->first())
    @foreach ($steps as $key => $step)
        @php($number++)
        @php($open = $active === $key || ($active === 'overview' && $key === $firstCurrent))
        <a href="{{ \App\Filament\Staff\Pages\ContractSetup::getUrl(['contract' => $slug, 'step' => $key]) }}" wire:navigate data-step="{{ $key }}" @if ($open) aria-current="step" @endif
            @class(['flex min-w-0 flex-1 items-center gap-3 rounded-[10px] px-3 py-2.5', 'border border-[#e4e7ec] bg-white shadow-[0_1px_2px_#1018280d] dark:bg-gray-900' => $open, 'hover:bg-white/60' => ! $open])>
            @if ($step['state'] === 'done')
                <span class="flex size-[26px] shrink-0 items-center justify-center rounded-full bg-[#242256] text-white"><x-filament::icon icon="heroicon-m-check" class="size-3.5" /></span>
            @elseif ($step['state'] === 'current' || $open)
                <span class="flex size-[26px] shrink-0 items-center justify-center rounded-full border border-[#242256] bg-[#eeeef8] text-xs font-medium leading-4 text-[#302d73]">{{ $number }}</span>
            @else
                <span class="flex size-[26px] shrink-0 items-center justify-center rounded-full border border-[#d0d5dd] bg-white text-xs font-medium leading-4 text-[#667085]">{{ $number }}</span>
            @endif
            <span class="flex min-w-0 flex-col gap-px">
                <span @class(['truncate text-[13px] font-medium leading-[18px]', 'text-[#0e1726] dark:text-white' => $open || $step['state'] !== 'todo', 'text-[#475467]' => ! $open && $step['state'] === 'todo'])>{{ $step['label'] }}</span>
                <span class="truncate text-xs font-medium leading-4 text-[#667085]">{{ $step['state'] === 'current' ? 'In progress' : $step['status'] }}</span>
            </span>
        </a>
    @endforeach
</nav>
