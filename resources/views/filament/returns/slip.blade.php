{{-- A returns slip: plain HTML for the browser's print button. Escaped output only. --}}
<div class="space-y-4 text-sm text-gray-950 dark:text-white">
    <div class="flex items-start justify-between gap-4">
        <div>
            <h3 class="text-lg font-semibold">Returns slip {{ $slip['rma'] }}</h3>
            <p class="text-gray-500 dark:text-gray-400">{{ $slip['contract'] }}, order #{{ $slip['order_id'] }}, requested {{ $slip['requested_on'] }}</p>
        </div>
        <button type="button" onclick="window.print()" class="print:hidden rounded-lg bg-gray-100 px-3 py-1.5 text-sm font-medium text-gray-800 hover:bg-gray-200">Print this slip</button>
    </div>

    <dl class="grid grid-cols-2 gap-2">
        <div><dt class="text-gray-500 dark:text-gray-400">Why</dt><dd class="font-medium">{{ $slip['kind'] }}: {{ $slip['reason'] }}</dd></div>
        <div><dt class="text-gray-500 dark:text-gray-400">Status</dt><dd class="font-medium">{{ $slip['status'] }}</dd></div>
        @if ($slip['note'] !== null)
            <div class="col-span-2"><dt class="text-gray-500 dark:text-gray-400">Note</dt><dd class="font-medium">{{ $slip['note'] }}</dd></div>
        @endif
    </dl>

    <table class="w-full divide-y divide-gray-200 text-start dark:divide-white/5">
        <thead>
            <tr>
                <th class="py-2 text-start font-semibold">Item</th>
                <th class="py-2 text-end font-semibold">Qty</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-white/5">
            @foreach ($slip['lines'] as $line)
                <tr>
                    <td class="py-2">{{ $line['label'] }}</td>
                    <td class="py-2 text-end">{{ $line['quantity'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <p class="rounded-lg bg-gray-50 p-3 text-gray-700 dark:bg-white/5 dark:text-gray-200">{{ $slip['how_to_send'] }}</p>
</div>
