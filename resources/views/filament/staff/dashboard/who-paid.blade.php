<x-filament-widgets::widget>
    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900" data-test="who-paid">
        <div class="border-b border-gray-200 p-4 dark:border-white/10"><h2 class="text-base font-semibold text-gray-900 dark:text-white">Who paid</h2><p class="text-xs text-gray-500">Net of refunds, GST included</p></div>
        <ul class="divide-y divide-gray-100 dark:divide-white/5">
            @foreach ($rows as $row)
                <li class="flex items-center justify-between px-4 py-3 text-sm" data-payer="{{ \Illuminate\Support\Str::slug($row['label']) }}">
                    <span class="text-gray-700 dark:text-gray-300">{{ $row['label'] }} <span class="text-xs text-gray-500">{{ $total > 0 ? round($row['cents'] / $total * 100) : 0 }}%</span></span>
                    <span class="font-semibold">{{ \App\Lunar\Staff\Cents::format($row['cents']) }}</span>
                </li>
            @endforeach
        </ul>
    </div>
</x-filament-widgets::widget>
