{{-- One return for staff: the slip, what was received, and the refunds it caused. Escaped output only. --}}
<x-filament-panels::page>
    <div class="space-y-6 text-sm text-gray-950 dark:text-white">
        @include('filament.returns.slip', ['slip' => $slip])

        <div>
            <h3 class="mb-1 font-semibold">Receipt and result</h3>
            <table class="w-full divide-y divide-gray-200 text-start dark:divide-white/5">
                <thead>
                    <tr>
                        <th class="py-2 text-start font-semibold">Item</th>
                        <th class="py-2 text-end font-semibold">Asked</th>
                        <th class="py-2 text-end font-semibold">Received</th>
                        <th class="py-2 text-start font-semibold">Condition</th>
                        <th class="py-2 text-end font-semibold">Accepted</th>
                        <th class="py-2 text-end font-semibold">Refunded</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200 dark:divide-white/5">
                    @foreach ($parts as $index => $part)
                        <tr>
                            <td class="py-2">{{ $slip['lines'][$index]['label'] ?? 'Item' }}</td>
                            <td class="py-2 text-end">{{ $part->quantity }}</td>
                            <td class="py-2 text-end">{{ $part->received_quantity ?? '—' }}</td>
                            <td class="py-2">{{ $part->condition === null ? '—' : ($conditions[$part->condition] ?? $part->condition) }}</td>
                            <td class="py-2 text-end">{{ $part->accepted_quantity ?? '—' }}</td>
                            <td class="py-2 text-end">{{ $part->refunded_cents > 0 ? \App\Lunar\Staff\Cents::format($part->refunded_cents) : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($return->decision_note !== null)
            <p><span class="text-gray-500 dark:text-gray-400">Decision note:</span> {{ $return->decision_note }}</p>
        @endif
        @if ($return->outside_window)
            <p class="text-amber-700 dark:text-amber-400">Taken after the return window as a faulty item, on a staff request.</p>
        @endif

        <div>
            <h3 class="mb-1 font-semibold">Card refunds from this return</h3>
            @if ($refunds->isEmpty())
                <p class="text-gray-500 dark:text-gray-400">None yet.</p>
            @else
                <ul class="space-y-1">
                    @foreach ($refunds as $refund)
                        <li>Refund #{{ $refund->id }}: {{ \App\Lunar\Staff\Cents::format($refund->amount_cents) }}, {{ $refund->status->value }}</li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</x-filament-panels::page>
