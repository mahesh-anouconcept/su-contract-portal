{{-- Overview, Figma 16:3: figures row, "needs attention" card; set-up, client admins on the right (372 px). --}}
@php
    $card = 'rounded-xl border border-[#e4e7ec] bg-white dark:border-white/10 dark:bg-gray-900';
    $tones = ['warning' => 'bg-[#fff7e6] text-[#a15c07]', 'info' => 'bg-[#eef4ff] text-[#2451c2]', 'violet' => 'bg-[#f4f0ff] text-[#5b3cc4]'];
    $complete = $progress['done'] === $progress['total'];
@endphp
<div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_372px]" data-test="hub-overview">
    <div class="flex flex-col gap-5">
        @php
            $thirty = $kpis['thirty'];
            $chip = fn (?float $change): ?array => $change === null ? null : ['up' => $change >= 0, 'text' => number_format(abs($change), 1).'%'];
            $cards = [];
            if ($thirty !== null) {
                $cards[] = ['key' => 'spend', 'label' => 'Spend, 30 days', 'value' => \App\Orders\OrderSummary::dollars($thirty['spend']['cents']), 'chip' => $chip($thirty['spend']['change']), 'vs' => 'vs '.\App\Orders\OrderSummary::dollars($thirty['spend']['previous']), 'note' => null];
                $cards[] = ['key' => 'orders', 'label' => 'Orders, 30 days', 'value' => number_format($thirty['orders']['count']), 'chip' => $chip($thirty['orders']['change']), 'vs' => 'vs '.number_format($thirty['orders']['previous']), 'note' => null];
            }
            if ($kpis['showAllowance']) {
                $allowance = $kpis['allowance'];
                $cards[] = ['key' => 'allowance', 'label' => 'Allowance used this year', 'value' => $allowance === null ? 'No allowance' : $allowance['percent'].'%', 'muted' => $allowance === null, 'chip' => null, 'vs' => null, 'note' => $allowance === null ? null : number_format($allowance['used']).' of '.number_format($allowance['total']).' units'];
            }
            if ($kpis['owed'] !== null) {
                $owed = $kpis['owed'];
                $cards[] = ['key' => 'owed', 'label' => 'Owed on open invoices', 'value' => \App\Orders\OrderSummary::dollars($owed['cents']), 'chip' => null, 'vs' => null, 'note' => $owed['count'] === 0 ? 'Nothing owed' : $owed['count'].($owed['count'] === 1 ? ' invoice' : ' invoices').($owed['due'] ? ' · due '.$owed['due'] : '')];
            }
        @endphp
        @if ($cards !== [])
            <div class="grid grid-cols-2 gap-3 md:grid-cols-4" data-test="hub-figures">
                @foreach ($cards as $kpi)
                    <div class="{{ $card }} flex flex-col gap-1.5 p-4" data-kpi="{{ $kpi['key'] }}">
                        <p class="whitespace-nowrap text-xs font-medium leading-4 tracking-[-0.1px] text-[#475467]">{{ $kpi['label'] }}</p>
                        <p @class(['text-[22px] font-semibold leading-[30px] tracking-[-0.3px] tabular-nums', 'text-[#0e1726] dark:text-white' => ! ($kpi['muted'] ?? false), 'text-[#667085] !text-base !font-medium' => $kpi['muted'] ?? false])>{{ $kpi['value'] }}</p>
                        @if ($kpi['chip'] || $kpi['vs'])
                            <p class="flex items-center gap-1.5 text-xs font-medium leading-4 text-[#667085]">
                                @if ($kpi['chip'])
                                    <span @class(['inline-flex items-center gap-0.5 rounded-full px-1.5 py-px', 'bg-[#ecf8ef] text-[#1f7a42]' => $kpi['chip']['up'], 'bg-[#fdecec] text-[#b42323]' => ! $kpi['chip']['up']])><x-filament::icon :icon="$kpi['chip']['up'] ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down'" class="size-3" />{{ $kpi['chip']['text'] }}</span>
                                @endif
                                {{ $kpi['vs'] }}
                            </p>
                        @elseif ($kpi['note'])
                            <p class="whitespace-nowrap text-xs font-medium leading-4 tracking-[-0.1px] text-[#667085]">{{ $kpi['note'] }}</p>
                        @endif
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
                    @if (isset($row['url']))
                        <a href="{{ $row['url'] }}" class="flex h-[30px] shrink-0 items-center rounded-md border border-[#d0d5dd] bg-white px-2.5 text-[13px] font-medium leading-[18px] text-[#0e1726] shadow-[0_1px_1px_#1018280d] hover:bg-[#f6f7f9]">{{ $row['label'] }}</a>
                    @else
                                            <button type="button" wire:click="setTab('{{ $row['tab'] }}')" class="h-[30px] shrink-0 rounded-md border border-[#d0d5dd] bg-white px-2.5 text-[13px] font-medium leading-[18px] text-[#0e1726] shadow-[0_1px_1px_#1018280d] hover:bg-[#f6f7f9]">{{ $row['label'] }}</button>
                    @endif
                </div>
            @endforeach
        </div>

        @if ($recent !== null)
            <div class="{{ $card }} overflow-hidden" data-test="hub-recent-orders">
                <div class="flex items-center px-5 pb-3 pt-[18px]">
                    <h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">Recent orders</h2>
                    @if ($ordersUrl)
                        <a href="{{ $ordersUrl }}" class="inline-flex items-center gap-1 text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline">All {{ number_format($recent['count']) }} {{ $recent['count'] === 1 ? 'order' : 'orders' }} <x-filament::icon icon="heroicon-m-arrow-right" class="size-3.5" /></a>
                    @endif
                </div>
                @forelse ($recent['rows'] as $order)
                    @php
                        $badge = ['success' => 'bg-[#ecf8ef] text-[#1f7a42]', 'warning' => 'bg-[#fff7e6] text-[#a15c07]', 'danger' => 'bg-[#fdecec] text-[#b42323]', 'info' => 'bg-[#eef4ff] text-[#2451c2]', 'primary' => 'bg-[#eeeef8] text-[#302d73]'][$order['color']] ?? 'bg-[#eef0f3] text-[#344054]';
                    @endphp
                    <div class="flex items-center gap-3 border-t border-[#eef0f3] px-5 py-2.5 dark:border-white/5" data-order="{{ $order['ref'] }}">
                        <span style="font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace" class="w-[108px] shrink-0 text-[13px] leading-[18px] text-[#0e1726] dark:text-white">{{ $order['ref'] }}</span>
                        <span class="flex min-w-0 flex-1 flex-col gap-px">
                            <span class="truncate text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">{{ $order['person'] }}</span>
                            <span class="truncate text-xs font-medium leading-4 text-[#667085]">{{ $order['account'] }}</span>
                        </span>
                        <span class="shrink-0 text-[13px] font-medium tabular-nums leading-[18px] text-[#0e1726] dark:text-white">{{ $order['total'] }}</span>
                        <span class="flex w-[150px] shrink-0 justify-start"><span class="inline-flex items-center gap-1.5 rounded-full px-2 text-xs font-medium leading-5 {{ $badge }}"><span class="size-1.5 rounded-full bg-current"></span>{{ $order['label'] }}</span></span>
                    </div>
                @empty
                    <p class="border-t border-[#eef0f3] px-5 py-4 text-[13px] leading-[18px] text-[#667085] dark:border-white/5">No orders in this contract yet.</p>
                @endforelse
            </div>
        @endif
    </div>

    <div class="flex flex-col gap-5">
        <div class="{{ $card }} flex flex-col gap-2.5 p-5" data-test="hub-progress" x-data="{ open: {{ $complete ? 'false' : 'true' }} }">
            <div class="flex items-center gap-2.5">
                <span @class(['flex size-7 shrink-0 items-center justify-center rounded-full', 'bg-[#ecf8ef] text-[#1f7a42]' => $complete, 'bg-[#fff7e6] text-[#a15c07]' => ! $complete])><x-filament::icon :icon="$complete ? 'heroicon-m-check' : 'heroicon-m-clock'" class="size-3.5" /></span>
                <span class="flex min-w-0 flex-1 flex-col">
                    <span class="text-sm font-medium leading-5 text-[#0e1726] dark:text-white">{{ $complete ? 'Set-up complete' : 'Set-up in progress' }}</span>
                    <span class="text-xs font-medium leading-4 text-[#667085]" data-progress="{{ $progress['percent'] }}">{{ $progress['done'] }} of {{ $progress['total'] }} tasks{{ $publishedOn ? ' · published '.$publishedOn : '' }}</span>
                </span>
                @if ($complete)
                    <button type="button" x-on:click="open = ! open" x-text="open ? 'Hide' : 'View'" class="text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline">View</button>
                @endif
            </div>
            <div class="h-1.5 w-full overflow-hidden rounded-[3px] bg-[#eef0f3]" role="progressbar" aria-valuenow="{{ $progress['percent'] }}" aria-valuemin="0" aria-valuemax="100">
                <div class="h-1.5 rounded-[3px] bg-[#2e9e57]" style="width: {{ $progress['percent'] }}%"></div>
            </div>
            <ul class="mt-1 flex flex-col gap-3" @if ($complete) x-show="open" x-cloak @endif data-test="hub-steps">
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

        @if ($showAdmins)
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
        @endif

        @if ($rules !== [])
            <div class="{{ $card }} flex flex-col gap-3 p-5" data-test="hub-rules">
                <div class="flex items-center gap-2">
                    <x-filament::icon icon="heroicon-m-bolt" class="size-4 text-[#475467]" />
                    <h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">How this contract works</h2>
                    @if ($rulesUrl)
                        <a href="{{ $rulesUrl }}" class="text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline">Edit</a>
                    @endif
                </div>
                <ul class="flex flex-col gap-2 pl-1">
                    @foreach ($rules as $rule)
                        <li class="flex gap-2 text-[13px] leading-[18px] text-[#475467]"><span class="mt-[7px] size-1 shrink-0 rounded-full bg-[#98a2b3]"></span><span>{{ $rule }}</span></li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($billing !== [])
            <div class="{{ $card }} flex flex-col gap-3 p-5" data-test="hub-billing">
                <h2 class="text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">Billing</h2>
                <dl class="flex flex-col gap-2.5">
                    @foreach ($billing as [$term, $detail])
                        <div class="flex gap-4 text-[13px] leading-[18px]"><dt class="w-[100px] shrink-0 text-[#667085]">{{ $term }}</dt><dd class="min-w-0 break-words text-[#0e1726] dark:text-white">{{ $detail }}</dd></div>
                    @endforeach
                </dl>
            </div>
        @endif

        <div class="{{ $card }} flex flex-col gap-1 p-5">
            <h2 class="text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">In this contract</h2>
            <p class="text-[13px] leading-[18px] text-[#475467]">{{ number_format($people) }} {{ $people === 1 ? 'person' : 'people' }} in {{ number_format($accounts) }} {{ $accounts === 1 ? 'account' : 'accounts' }}.</p>
            @if ($accessUrl)
                <a href="{{ $accessUrl }}" class="text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline">Who at Southern Uniforms can see this contract</a>
            @endif
        </div>
    </div>
</div>
