<x-filament-widgets::widget>
    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900" data-test="needs-attention">
        <div class="border-b border-gray-200 p-4 dark:border-white/10">
            <h2 class="text-base font-semibold text-gray-900 dark:text-white">Needs attention</h2>
            <p class="text-xs text-gray-500">Click a line to open the matching list.</p>
        </div>
        <ul class="divide-y divide-gray-100 dark:divide-white/5">
            @foreach ($tiles as $tile)
                <li>
                    <a href="{{ $tile['url'] }}" class="flex items-center justify-between gap-3 px-4 py-3 hover:bg-gray-50 dark:hover:bg-white/5" data-tile="{{ $tile['key'] }}">
                        <span>
                            <span class="block text-sm font-medium text-gray-900 dark:text-white">{{ $tile['label'] }}</span>
                            <span class="block text-xs text-gray-500">{{ $tile['note'] }}</span>
                        </span>
                        <span class="text-lg font-semibold text-gray-900 dark:text-white" data-count>{{ number_format($tile['count']) }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </div>
</x-filament-widgets::widget>
