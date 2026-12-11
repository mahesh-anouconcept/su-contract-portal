<x-filament-widgets::widget>
    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900" data-test="top-products">
        <div class="border-b border-gray-200 p-4 dark:border-white/10"><h2 class="text-base font-semibold text-gray-900 dark:text-white">Top products</h2><p class="text-xs text-gray-500">Units in the period</p></div>
        <ul class="divide-y divide-gray-100 dark:divide-white/5">
            @forelse ($rows as $row)
                <li class="flex items-center justify-between px-4 py-3 text-sm"><span>{{ $row['name'] }}@if ($row['option'])<span class="block text-xs text-gray-500">{{ $row['option'] }}</span>@endif</span><span class="font-semibold">{{ number_format($row['units']) }}</span></li>
            @empty
                <li class="px-4 py-6 text-center text-sm text-gray-500">No products ordered in this period.</li>
            @endforelse
        </ul>
    </div>
</x-filament-widgets::widget>
