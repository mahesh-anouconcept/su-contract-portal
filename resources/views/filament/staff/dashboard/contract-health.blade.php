<x-filament-widgets::widget>
    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900" data-test="contract-health">
        <div class="flex items-center justify-between border-b border-gray-200 p-4 dark:border-white/10">
            <div>
                <h2 class="text-base font-semibold text-gray-900 dark:text-white">Contract health</h2>
                <p class="text-xs text-gray-500">Soonest ending first</p>
            </div>
            <a href="{{ $all }}" class="text-sm text-primary-600">All contracts</a>
        </div>
        <div class="overflow-x-auto"><table class="w-full text-left text-sm">
            <thead class="text-xs text-gray-500">
                <tr><th class="px-4 py-2">Contract</th><th class="px-2 py-2">Set-up</th><th class="px-2 py-2">Ends</th>@if ($showWaiting)<th class="px-2 py-2 text-right">Waiting</th>@endif @if ($showOverdue)<th class="px-4 py-2 text-right">Overdue</th>@endif</tr>
            </thead>
            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                @forelse ($rows as $row)
                    <tr data-contract="{{ $row['id'] }}">
                        <td class="px-4 py-2"><div class="font-medium text-gray-900 dark:text-white">{{ $row['name'] }}</div><div class="mt-1 flex"><x-filament::badge size="sm" :color="$row['status']->color()">{{ $row['status']->label() }}</x-filament::badge></div></td>
                        <td class="px-2 py-2" data-progress="{{ $row['progress'] }}"><div class="h-1.5 w-14 rounded-full bg-gray-100"><div class="h-1.5 rounded-full bg-primary-600" style="width: {{ (int) $row['progress'] }}%"></div></div><span class="text-xs text-gray-500">{{ $row['progress'] }}%</span></td>
                        <td class="whitespace-nowrap px-2 py-2 text-gray-600"><div>{{ $row['ends_on']?->format('d/m/Y') ?? 'No end date' }}</div>@if ($row['days_left'] !== null && $row['days_left'] >= 0)<div class="text-xs text-gray-500">{{ $row['days_left'] }} days left</div>@endif</td>
                        @if ($showWaiting)<td class="px-2 py-2 text-right">{{ $row['waiting'] }}</td>@endif @if ($showOverdue)<td class="px-4 py-2 text-right">{{ $row['overdue'] }}</td>@endif
                    </tr>
                @empty
                    <tr><td class="px-4 py-6 text-center text-gray-500" colspan="5">No contracts to show.</td></tr>
                @endforelse
            </tbody>
        </table></div>
    </div>
</x-filament-widgets::widget>
