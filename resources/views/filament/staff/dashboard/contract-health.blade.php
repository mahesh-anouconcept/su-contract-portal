<x-filament-widgets::widget>
    <div class="su-card" data-test="contract-health">
        @include('filament.staff.dashboard.card-head', ['title' => 'Contract health', 'caption' => 'Live contracts and contracts being set up', 'link' => $all, 'linkLabel' => 'All contracts'])
        <div class="overflow-x-auto"><table class="w-full text-left">
            <thead class="su-caption border-y border-(--border-subtle) bg-(--bg-subtle)">
                <tr>
                    <th class="px-5 py-2.5 font-medium">Contract</th>
                    <th class="w-[120px] px-0 py-2.5 font-medium">Set-up</th>
                    @if ($showOrders)<th class="w-[70px] px-0 py-2.5 text-center font-medium">Orders</th><th class="w-[100px] px-0 py-2.5 text-center font-medium">Spend 30d</th>@endif
                    @if ($showWaiting)<th class="w-[70px] px-0 py-2.5 text-center font-medium">Waiting</th>@endif
                    <th class="w-[150px] px-4 py-2.5 font-medium">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr class="border-b border-(--border-subtle) last:border-b-0" data-contract="{{ $row['id'] }}">
                        <td class="px-5 py-[11px]">
                            <div class="flex items-center gap-2.5">
                                <span class="flex size-7 shrink-0 items-center justify-center rounded-[7px] text-xs leading-4 font-medium text-white" style="background-color: {{ $row['colour'] }}" aria-hidden="true">{{ $row['initials'] }}</span>
                                <div class="min-w-0">
                                    <p class="su-small-strong truncate">{{ $row['name'] }}</p>
                                    <p class="su-caption whitespace-nowrap">{{ $row['sub'] }}</p>
                                </div>
                            </div>
                        </td>
                        <td class="px-0 py-[11px]" data-progress="{{ $row['progress'] }}">
                            <div class="flex items-center gap-2">
                                <div class="su-track h-1.5 w-16"><span @class(['bg-(--status-success-dot)' => $row['progress'] >= 100, 'bg-(--status-warning-dot)' => $row['progress'] < 100]) style="width: {{ (int) $row['progress'] }}%"></span></div>
                                <span class="text-xs leading-4 font-medium text-(--text-secondary)">{{ $row['progress'] }}%</span>
                            </div>
                        </td>
                        @if ($showOrders)
                            <td class="px-0 py-[11px] text-center text-[13px] leading-[18px] text-(--text-primary)">{{ $row['orders'] === null ? '—' : number_format($row['orders']) }}</td>
                            <td class="px-0 py-[11px] text-center text-[13px] leading-[18px] text-(--text-primary)">{{ $row['cents'] === null ? '—' : '$'.number_format(round($row['cents'] / 100)) }}</td>
                        @endif
                        @if ($showWaiting)<td class="px-0 py-[11px] text-center text-[13px] leading-[18px] text-(--text-primary)">{{ $row['orders'] === null ? '—' : $row['waiting'] }}</td>@endif
                        <td class="px-4 py-[11px]"><span class="su-pill su-tone-{{ $row['tone'] }}">{{ $row['state'] }}</span></td>
                    </tr>
                @empty
                    <tr><td class="su-small px-5 py-6 text-center" colspan="6">No contracts to show.</td></tr>
                @endforelse
            </tbody>
        </table></div>
    </div>
</x-filament-widgets::widget>
