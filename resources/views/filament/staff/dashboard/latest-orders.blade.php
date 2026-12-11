<x-filament-widgets::widget>
    <div class="rounded-xl border border-gray-200 bg-white shadow-sm dark:border-white/10 dark:bg-gray-900" data-test="latest-orders">
        <div class="flex items-center justify-between border-b border-gray-200 p-4 dark:border-white/10">
            <h2 class="text-base font-semibold text-gray-900 dark:text-white">Latest orders</h2>
            <a href="{{ $all }}" class="text-sm text-primary-600">All orders</a>
        </div>
        <table class="w-full text-left text-sm">
            <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                @forelse ($rows as $row)
                    <tr>
                        <td class="px-4 py-2"><a href="{{ $row['url'] }}" class="font-medium text-primary-600">{{ $row['number'] }}</a></td>
                        <td class="px-2 py-2 text-gray-700 dark:text-gray-300">{{ $row['contract'] }}<span class="block text-xs text-gray-500">{{ $row['person'] }}</span></td>
                        <td class="px-2 py-2"><x-filament::badge :color="$row['state']->color()">{{ $row['state']->label() }}</x-filament::badge></td>
                        <td class="px-4 py-2 text-right">{{ $row['total'] }}</td>
                    </tr>
                @empty
                    <tr><td class="px-4 py-6 text-center text-gray-500">No orders yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-widgets::widget>
