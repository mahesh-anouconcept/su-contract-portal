<x-filament-widgets::widget>
    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900" data-test="recent-activity">
        <div class="border-b border-gray-200 p-4 dark:border-white/10"><h2 class="text-base font-semibold text-gray-900 dark:text-white">Recent activity</h2><p class="text-xs text-gray-500">Newest changes first</p></div>
        <ul class="divide-y divide-gray-100 dark:divide-white/5">
            @forelse ($rows as $row)
                <li class="px-4 py-3 text-sm"><span class="block text-gray-900 dark:text-white">{{ $row['text'] }}</span><span class="block text-xs text-gray-500">{{ $row['contract'] ? $row['contract'].' · ' : '' }}{{ $row['when']->diffForHumans() }}</span></li>
            @empty
                <li class="px-4 py-6 text-center text-sm text-gray-500">No activity yet.</li>
            @endforelse
        </ul>
        <div class="border-t border-gray-100 p-3 text-right dark:border-white/5"><a href="{{ $all }}" class="text-sm text-primary-600">Activity log</a></div>
    </div>
</x-filament-widgets::widget>
