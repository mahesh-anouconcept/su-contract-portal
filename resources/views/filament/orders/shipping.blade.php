{{-- Shipments, tracking and cancelled units of one order. Escaped output only; the link is built by TrackingLink. --}}
<div class="space-y-3 text-sm text-gray-950 dark:text-white">
    <div>
        <h3 class="mb-1 font-semibold">Shipping</h3>
        @if ($shipping['shipments'] === [])
            <p class="text-gray-500 dark:text-gray-400">Nothing has shipped yet.</p>
        @else
            <ul class="space-y-1">
                @foreach ($shipping['shipments'] as $shipment)
                    <li>
                        {{ $shipment['date'] }}: {{ $shipment['units'] }} {{ $shipment['units'] === 1 ? 'item' : 'items' }}
                        @if ($shipment['carrier'] !== '') by {{ $shipment['carrier'] }}@endif{{ $shipment['tracking'] !== '' ? ', tracking' : '' }}
                        @if ($shipment['tracking'] !== '')
                            @if ($shipment['url'] !== null)
                                <a href="{{ $shipment['url'] }}" target="_blank" rel="noopener noreferrer" class="text-primary-600 underline">{{ $shipment['tracking'] }}</a>
                            @else
                                {{ $shipment['tracking'] }}
                            @endif
                        @endif
                        @if ($shipment['note'] !== null) <span class="text-danger-600">({{ $shipment['note'] }})</span> @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    @if (collect($shipping['lines'])->contains(fn ($line) => $line['shipped'] > 0 || $line['cancelled'] > 0))
        <table class="w-full text-left">
            <thead><tr class="text-gray-500 dark:text-gray-400"><th>Item</th><th>Ordered</th><th>Shipped</th><th>Cancelled</th></tr></thead>
            <tbody>
                @foreach ($shipping['lines'] as $line)
                    <tr><td>{{ $line['label'] }}</td><td>{{ $line['quantity'] }}</td><td>{{ $line['shipped'] }}</td><td>{{ $line['cancelled'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
