{{-- Spend by branch and month. Escaped output only. --}}
<div class="text-sm text-gray-950 dark:text-white">
    @if ($rows === [])
        <p class="py-6 text-gray-500 dark:text-gray-400">No orders in this period.</p>
    @else
        <table class="w-full divide-y divide-gray-200 text-start dark:divide-white/5">
            <thead>
                <tr>
                    <th class="py-2 text-start font-semibold">Month</th>
                    <th class="py-2 text-start font-semibold">Branch</th>
                    <th class="py-2 text-end font-semibold">Orders</th>
                    <th class="py-2 text-end font-semibold">Employer paid</th>
                    <th class="py-2 text-end font-semibold">Paid by card</th>
                    <th class="py-2 text-end font-semibold">Total</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/5">
                @foreach ($rows as $row)
                    <tr>
                        <td class="py-2">{{ $row['month'] }}</td>
                        <td class="py-2">{{ $row['branch'] }}</td>
                        <td class="py-2 text-end">{{ $row['orders'] }}</td>
                        <td class="py-2 text-end">{{ $row['employer'] }}</td>
                        <td class="py-2 text-end">{{ $row['card'] }}</td>
                        <td class="py-2 text-end">{{ $row['total'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
