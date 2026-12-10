{{-- An order's people, lines (with who pays each), totals and history. Escaped output only. --}}
<div class="space-y-4 text-sm text-gray-950 dark:text-white">
    <dl class="grid grid-cols-2 gap-2">
        <div><dt class="text-gray-500 dark:text-gray-400">Placed by</dt><dd class="font-medium">{{ $summary['buyer'] }}</dd></div>
        <div><dt class="text-gray-500 dark:text-gray-400">For</dt><dd class="font-medium">{{ $summary['wearer'] }}</dd></div>
        <div><dt class="text-gray-500 dark:text-gray-400">Status</dt><dd class="font-medium">{{ $summary['state'] }}</dd></div>
    </dl>

    <table class="w-full divide-y divide-gray-200 text-start dark:divide-white/5">
        <thead>
            <tr>
                <th class="py-2 text-start font-semibold">Item</th>
                <th class="py-2 text-end font-semibold">Qty</th>
                <th class="py-2 text-start font-semibold">Who pays</th>
                <th class="py-2 text-end font-semibold">Total</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-white/5">
            @foreach ($summary['lines'] as $line)
                <tr>
                    <td class="py-2">
                        {{ $line['label'] }}
                        @if ($line['allowance'] !== null)
                            <span class="block text-xs text-gray-500 dark:text-gray-400">{{ $line['allowance'] }}</span>
                        @endif
                    </td>
                    <td class="py-2 text-end">{{ $line['quantity'] }}</td>
                    <td class="py-2">{{ $line['payer'] }}</td>
                    <td class="py-2 text-end">{{ $line['total'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <dl class="grid grid-cols-3 gap-2">
        <div><dt class="text-gray-500 dark:text-gray-400">Employer pays</dt><dd class="font-medium">{{ $summary['employer_total'] }}</dd></div>
        <div><dt class="text-gray-500 dark:text-gray-400">Paid by card</dt><dd class="font-medium">{{ $summary['card_total'] }}</dd></div>
        <div><dt class="text-gray-500 dark:text-gray-400">GST included</dt><dd class="font-medium">{{ $summary['gst_total'] }}</dd></div>
    </dl>

    <div>
        <h3 class="mb-1 font-semibold">History</h3>
        <ul class="space-y-1">
            @foreach ($summary['trail'] as $event)
                <li><span class="text-gray-500 dark:text-gray-400">{{ $event['when'] }}</span> {{ $event['text'] }}</li>
            @endforeach
        </ul>
    </div>
</div>
