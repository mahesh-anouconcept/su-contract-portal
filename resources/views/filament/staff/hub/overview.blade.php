{{-- Overview, Figma 16:3: figures row, "needs attention" card; set-up, client admins on the right (372 px). --}}
@php
    $card = 'rounded-xl border border-[#e4e7ec] bg-white dark:border-white/10 dark:bg-gray-900';
    $tones = ['warning' => 'bg-[#fff7e6] text-[#a15c07]', 'info' => 'bg-[#eef4ff] text-[#2451c2]', 'violet' => 'bg-[#f4f0ff] text-[#5b3cc4]'];
    $complete = $progress['done'] === $progress['total'];
@endphp
<div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_372px]" data-test="hub-overview">
    <div class="flex flex-col gap-5">
        @if ($figures !== null)
            <div class="grid grid-cols-2 gap-3 md:grid-cols-4" data-test="hub-figures">
                @foreach ([
                    ['Employer pays, this month', $figures['month']['employer'], $figures['month']['orders'].' '.($figures['month']['orders'] === 1 ? 'order' : 'orders')],
                    ['Card pays, this month', $figures['month']['card'], null],
                    ['Employer pays, this year', $figures['year']['employer'], $figures['year']['orders'].' '.($figures['year']['orders'] === 1 ? 'order' : 'orders')],
                    ['Card pays, this year', $figures['year']['card'], null],
                ] as [$label, $value, $note])
                    <div class="{{ $card }} flex flex-col gap-1.5 p-4">
                        <p class="text-xs font-medium leading-4 text-[#475467]">{{ $label }}</p>
                        <p class="text-lg font-semibold leading-[26px] tracking-[-0.2px] tabular-nums text-[#0e1726] dark:text-white">{{ $value }}</p>
                        @if ($note)<p class="text-xs font-medium leading-4 text-[#667085]">{{ $note }}</p>@endif
                    </div>
                @endforeach
            </div>
        @endif

        <div class="{{ $card }} overflow-hidden" data-test="hub-attention">
            <div class="flex flex-col gap-0.5 px-5 pb-3 pt-[18px]">
                <h2 class="text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">Needs attention in this contract</h2>
                <p class="text-xs font-medium leading-4 text-[#667085]">{{ $attention === [] ? 'Nothing needs doing right now.' : 'Each opens the place to fix it' }}</p>
            </div>
            @foreach ($attention as $row)
                <div class="flex items-center gap-3 border-t border-[#eef0f3] px-5 py-3 dark:border-white/5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-lg {{ $tones[$row['tone']] }}"><x-filament::icon :icon="$row['icon']" class="size-4" /></span>
                    <span class="flex min-w-0 flex-1 flex-col gap-px">
                        <span class="text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">{{ $row['title'] }}</span>
                        <span class="text-xs font-medium leading-4 text-[#667085]">{{ $row['note'] }}</span>
                    </span>
                    <button type="button" wire:click="setTab('{{ $row['tab'] }}')" class="h-[30px] shrink-0 rounded-md border border-[#d0d5dd] bg-white px-2.5 text-[13px] font-medium leading-[18px] text-[#0e1726] shadow-[0_1px_1px_#1018280d] hover:bg-[#f6f7f9]">{{ $row['label'] }}</button>
                </div>
            @endforeach
        </div>
    </div>

    <div class="flex flex-col gap-5">
        <div class="{{ $card }} flex flex-col gap-2.5 p-5" data-test="hub-progress">
            <div class="flex items-center gap-2.5">
                <span @class(['flex size-7 shrink-0 items-center justify-center rounded-full', 'bg-[#ecf8ef] text-[#1f7a42]' => $complete, 'bg-[#fff7e6] text-[#a15c07]' => ! $complete])><x-filament::icon :icon="$complete ? 'heroicon-m-check' : 'heroicon-m-clock'" class="size-3.5" /></span>
                <span class="flex min-w-0 flex-1 flex-col">
                    <span class="text-sm font-medium leading-5 text-[#0e1726] dark:text-white">{{ $complete ? 'Set-up complete' : 'Set-up in progress' }}</span>
                    <span class="text-xs font-medium leading-4 text-[#667085]" data-progress="{{ $progress['percent'] }}">{{ $progress['done'] }} of {{ $progress['total'] }} done</span>
                </span>
            </div>
            <div class="h-1.5 w-full overflow-hidden rounded-[3px] bg-[#eef0f3]" role="progressbar" aria-valuenow="{{ $progress['percent'] }}" aria-valuemin="0" aria-valuemax="100">
                <div class="h-1.5 rounded-[3px] bg-[#2e9e57]" style="width: {{ $progress['percent'] }}%"></div>
            </div>
            <ul class="mt-1 flex flex-col gap-3">
                @foreach ($progress['steps'] as $step)
                    <li class="flex items-start gap-3" data-step="{{ $step['key'] }}" data-done="{{ $step['done'] ? '1' : '0' }}">
                        <span @class(['mt-0.5 flex size-[18px] shrink-0 items-center justify-center rounded-full text-[11px]', 'bg-[#ecf8ef] text-[#1f7a42]' => $step['done'], 'border border-[#d0d5dd] text-transparent' => ! $step['done']])>{{ $step['done'] ? '✓' : '' }}</span>
                        <button type="button" wire:click="setTab('{{ $step['tab'] }}')" class="flex min-w-0 flex-1 flex-col gap-px text-left">
                            <span class="text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">{{ $step['label'] }}</span>
                            <span class="text-xs font-medium leading-4 text-[#667085]">{{ $step['detail'] }}</span>
                        </button>
                    </li>
                @endforeach
            </ul>
        </div>

        <div class="{{ $card }} flex flex-col gap-3 p-5" data-test="hub-admins">
            <div class="flex items-center">
                <h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">Client admins</h2>
                <button type="button" wire:click="setTab('people')" class="text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline">Manage</button>
            </div>
            @forelse ($admins as $admin)
                <div class="flex items-center gap-2.5">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-[#eeeef8] text-[13px] font-medium leading-[18px] text-[#302d73]">{{ collect(preg_split('/\s+/', trim($admin['name'])) ?: [])->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('') }}</span>
                    <span class="flex min-w-0 flex-1 flex-col">
                        <span class="text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">{{ $admin['name'] }}</span>
                        <span class="text-xs font-medium leading-4 text-[#667085]">Main admin · {{ $admin['pending'] ? 'Invitation pending' : 'Active' }}</span>
                    </span>
                </div>
            @empty
                <p class="text-[13px] leading-[18px] text-[#667085]">No main admin yet.</p>
            @endforelse
            @if ($canInvite)
                <button type="button" wire:click="mountAction('invitePeople')" class="flex h-9 w-full items-center justify-center gap-1.5 rounded-lg border border-[#d0d5dd] bg-white px-3.5 text-sm font-medium leading-5 text-[#0e1726] shadow-[0_1px_1px_#1018280d] hover:bg-[#f6f7f9]">
                    <x-filament::icon icon="heroicon-m-plus" class="size-4" /> Invite main admin or manager
                </button>
            @endif
        </div>

        <div class="{{ $card }} flex flex-col gap-1 p-5">
            <h2 class="text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">In this contract</h2>
            <p class="text-[13px] leading-[18px] text-[#475467]">{{ number_format($people) }} {{ $people === 1 ? 'person' : 'people' }} in {{ number_format($accounts) }} {{ $accounts === 1 ? 'account' : 'accounts' }}.</p>
            @if ($accessUrl)
                <a href="{{ $accessUrl }}" class="text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline">Who at Southern Uniforms can see this contract</a>
            @endif
        </div>
    </div>
</div>
