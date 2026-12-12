{{-- Set-up overview, Figma 14:292: the checklist on the left, "What staff will get", "Invites ready to send" and a note on the right. --}}
@php($card = 'rounded-xl border border-[#e4e7ec] bg-white dark:border-white/10 dark:bg-gray-900')
<div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_360px]" data-test="setup-overview">
    <div class="{{ $card }} overflow-hidden">
        <div class="flex items-center gap-4 px-6 pb-4 pt-5">
            <div class="flex min-w-0 flex-1 flex-col gap-1">
                <h2 class="text-lg font-semibold leading-[26px] tracking-[-0.2px] text-[#0e1726] dark:text-white">What’s left before you can publish</h2>
                <p class="text-[13px] leading-[18px] text-[#475467]">{{ $overview['done'] }} of {{ $overview['total'] }} tasks done. Required tasks are marked. Each opens the exact place to fix it.</p>
            </div>
            <div class="relative flex size-14 shrink-0 items-center justify-center" role="img" aria-label="{{ $overview['percent'] }} percent done">
                <svg viewBox="0 0 36 36" class="absolute inset-0 -rotate-90"><circle cx="18" cy="18" r="15.5" fill="none" stroke="#e4e7ec" stroke-width="3"/><circle cx="18" cy="18" r="15.5" fill="none" stroke="#242256" stroke-width="3" stroke-linecap="round" stroke-dasharray="{{ round($overview['percent'] * 0.974, 1) }} 97.4"/></svg>
                <span class="relative text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">{{ $overview['percent'] }}%</span>
            </div>
        </div>
        @foreach ($overview['groups'] as $group)
            <div class="border-y border-[#eef0f3] bg-[#fbfbfc] px-6 py-2.5 text-[11px] font-semibold uppercase leading-4 tracking-[0.6px] text-[#667085]">{{ $group['title'] }}</div>
            @foreach ($group['rows'] as $row)
                <div class="flex items-center gap-3 border-b border-[#eef0f3] px-6 py-3" data-row-done="{{ $row['done'] ? '1' : '0' }}">
                    @if ($row['done'])
                        <span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-[#2e9e57] text-white"><x-filament::icon icon="heroicon-m-check" class="size-3" /></span>
                    @else
                        <span class="size-5 shrink-0 rounded-full border border-[#d0d5dd]"></span>
                    @endif
                    <span @if (! empty($row['hint'])) title="{{ $row['hint'] }}" @endif @class(['min-w-0 flex-1 text-[13px] leading-[18px]', 'text-[#667085]' => $row['done'], 'text-[#0e1726] dark:text-white' => ! $row['done']])>{{ $row['label'] }}</span>
                    @if ($row['required'] && ($row['done'] || $row['action'] === null))
                        <span class="text-xs font-medium leading-4 text-[#667085]">Required</span>
                    @endif
                    @if ($row['action'])
                        @if ($row['required'])<span class="text-xs font-medium leading-4 text-[#667085]">Required</span>@endif
                        <a href="{{ \App\Filament\Staff\Pages\ContractSetup::getUrl(['contract' => $slug, 'step' => $row['step']]) }}" wire:navigate class="flex h-[30px] items-center rounded-md border border-[#d0d5dd] bg-white px-2.5 text-[13px] font-medium leading-[18px] text-[#0e1726] shadow-[0_1px_1px_#1018280d] hover:bg-[#f6f7f9]">{{ $row['action'] }}</a>
                    @endif
                </div>
            @endforeach
        @endforeach
    </div>

    <div class="flex flex-col gap-4">
        <div class="{{ $card }} flex flex-col gap-3 p-5">
            <h2 class="text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">What staff will get</h2>
            <p class="text-xs font-medium leading-4 text-[#667085]">A plain-English summary of this contract, written from the rules you choose.</p>
            <p class="flex gap-2.5 text-[13px] leading-[18px] text-[#475467]"><x-filament::icon icon="heroicon-o-users" class="mt-0.5 size-4 shrink-0 text-[#667085]" />{{ $headline }}</p>
            @foreach ($summary as $line)
                <p class="flex gap-2.5 text-[13px] leading-[18px] text-[#475467]"><x-filament::icon icon="heroicon-o-check-circle" class="mt-0.5 size-4 shrink-0 text-[#667085]" />{{ $line }}</p>
            @endforeach
        </div>
        <div class="{{ $card }} flex flex-col gap-3 p-5" data-test="setup-held">
            <h2 class="text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">Invites ready to send</h2>
            @forelse ($overview['held'] as $held)
                <div class="flex items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-[#eeeef8] text-[13px] font-medium leading-[18px] text-[#302d73]">{{ $held['initials'] }}</span>
                    <span class="flex min-w-0 flex-1 flex-col"><span class="truncate text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">{{ $held['name'] }}</span><span class="truncate text-xs font-medium leading-4 text-[#667085]">{{ $held['role'] }} · {{ $held['account'] }}</span></span>
                    <span class="text-xs font-medium leading-4 text-[#667085]">Sends on publish</span>
                </div>
            @empty
                <p class="text-[13px] leading-[18px] text-[#667085]">Nobody is waiting for an invite yet. Add the main admin in the People step.</p>
            @endforelse
        </div>
        <div class="flex gap-2.5 rounded-[10px] bg-[#eeeef8] p-3.5 text-[13px] leading-[18px] text-[#302d73]">
            <x-filament::icon icon="heroicon-m-information-circle" class="mt-0.5 size-4 shrink-0" />
            <p>You can leave and come back. {{ $client }} stays a draft until you publish, and you can roll back any version later.</p>
        </div>
    </div>
</div>
