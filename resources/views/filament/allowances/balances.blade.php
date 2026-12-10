{{-- One row per allowance group: what is left, what is on order, what has been used. Escaped output only. --}}
<div class="fi-section rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
    @if ($rows === [])
        <p class="p-6 text-sm text-gray-500 dark:text-gray-400">You don’t have an allowance yet.</p>
    @else
        <table class="w-full divide-y divide-gray-200 text-start text-sm dark:divide-white/5">
            <thead>
                <tr class="text-gray-950 dark:text-white">
                    <th class="px-4 py-3 text-start font-semibold">Item</th>
                    <th class="px-4 py-3 text-end font-semibold">Left</th>
                    <th class="px-4 py-3 text-end font-semibold">On order</th>
                    <th class="px-4 py-3 text-end font-semibold">Used</th>
                    <th class="px-4 py-3 text-start font-semibold">Resets</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/5">
                @foreach ($rows as $row)
                    <tr>
                        <td class="px-4 py-3 font-medium text-gray-950 dark:text-white">{{ $row['group'] }}</td>
                        <td class="px-4 py-3 text-end">{{ $row['available'] }}</td>
                        <td class="px-4 py-3 text-end">{{ $row['reserved'] }}</td>
                        <td class="px-4 py-3 text-end">{{ $row['used'] }}</td>
                        <td class="px-4 py-3 text-gray-500 dark:text-gray-400">{{ $row['available'] }} left until {{ $row['until'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
