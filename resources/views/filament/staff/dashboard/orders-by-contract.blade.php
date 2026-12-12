<x-filament-widgets::widget>
    <div class="su-card" data-test="orders-by-contract">
        @include('filament.staff.dashboard.card-head', ['title' => 'Orders by contract', 'caption' => null])
        <ul class="flex flex-col gap-3.5 px-5 pt-1 pb-5">
            @forelse ($rows as $row)
                <li data-orders-row="{{ $row['label'] }}">
                    <div class="flex items-center justify-between gap-2">
                        <span class="su-small">{{ $row['label'] }}</span>
                        <span class="su-small-strong">{{ number_format($row['orders']) }}</span>
                    </div>
                    <div class="su-track mt-1.5 h-1.5"><span style="width: {{ $row['width'] }}%; background-color: {{ $row['colour'] }}"></span></div>
                </li>
            @empty
                <li class="su-small py-6 text-center">No orders in this period.</li>
            @endforelse
        </ul>
    </div>
</x-filament-widgets::widget>
