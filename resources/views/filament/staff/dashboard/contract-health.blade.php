<x-filament-widgets::widget>
    <div class="su-card" data-test="contract-health">
        @include('filament.staff.dashboard.card-head', ['title' => 'Contract health', 'caption' => 'Live contracts and contracts being set up, soonest ending first', 'link' => $all, 'linkLabel' => 'All contracts'])
        <div class="overflow-x-auto"><table class="w-full text-left">
            <thead class="su-caption border-y border-(--border-subtle) bg-(--bg-subtle)">
                <tr><th class="px-5 py-2.5 font-medium">Contract</th><th class="px-2 py-2.5 font-medium">Set-up</th>@if ($showWaiting)<th class="px-4 py-2.5 text-right font-medium">Waiting</th>@endif @if ($showOverdue)<th class="px-4 py-2.5 text-right font-medium">Overdue</th>@endif<th class="px-4 py-2.5 font-medium">Status</th></tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr class="border-b border-(--border-subtle) last:border-b-0" data-contract="{{ $row['id'] }}">
                        <td class="px-5 py-[11px]">
                            <div class="flex items-center gap-2.5">
                                <span class="flex size-7 shrink-0 items-center justify-center rounded-[7px] text-xs leading-4 font-medium text-white" style="background-color: {{ $row['colour'] }}" aria-hidden="true">{{ $row['initials'] }}</span>
                                <div class="min-w-0">
                                    <p class="su-small-strong truncate">{{ $row['name'] }}</p>
                                    <p class="su-caption whitespace-nowrap">@if ($row['ends_on'])Ends {{ $row['ends_on']->format('d/m/Y') }}@if ($row['days_left'] !== null && $row['days_left'] >= 0) · {{ $row['days_left'] }} days left @endif @else No end date @endif</p>
                                </div>
                            </div>
                        </td>
                        <td class="px-2 py-[11px]" data-progress="{{ $row['progress'] }}">
                            <div class="flex items-center gap-2">
                                <div class="su-track h-1.5 w-16"><span @class(['bg-(--status-success-dot)' => $row['progress'] >= 100, 'bg-(--status-warning-dot)' => $row['progress'] < 100]) style="width: {{ (int) $row['progress'] }}%"></span></div>
                                <span class="text-xs leading-4 font-medium text-(--text-secondary)">{{ $row['progress'] }}%</span>
                            </div>
                        </td>
                        @if ($showWaiting)<td class="px-4 py-[11px] text-right text-[13px] leading-[18px] text-(--text-primary)">{{ $row['waiting'] }}</td>@endif
                        @if ($showOverdue)<td class="px-4 py-[11px] text-right text-[13px] leading-[18px] text-(--text-primary)">{{ $row['overdue'] }}</td>@endif
                        <td class="px-4 py-[11px]"><span class="su-pill su-tone-{{ $row['tone'] }}">{{ $row['status']->label() }}</span></td>
                    </tr>
                @empty
                    <tr><td class="su-small px-5 py-6 text-center" colspan="5">No contracts to show.</td></tr>
                @endforelse
            </tbody>
        </table></div>
    </div>
</x-filament-widgets::widget>
