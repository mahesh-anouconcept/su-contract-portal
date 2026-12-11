<x-filament-widgets::widget>
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" data-test="kpi-cards">
        @foreach ($cards as $card)
            <div class="rounded-xl border border-gray-200 bg-white p-4 shadow-sm dark:border-white/10 dark:bg-gray-900" data-kpi="{{ $card['key'] }}">
                <p class="text-sm text-gray-500">{{ $card['label'] }}</p>
                <p class="mt-1 text-2xl font-semibold text-gray-900 dark:text-white">{{ $card['value'] }}</p>
                @if (($card['change'] ?? null) !== null)
                    <p class="mt-1 text-xs {{ $card['change'] >= 0 ? 'text-success-600' : 'text-danger-600' }}">
                        {{ $card['change'] >= 0 ? '+' : '' }}{{ $card['change'] }}% vs the {{ $period->days() }} days before
                    </p>
                @elseif (isset($card['note']))
                    <p class="mt-1 text-xs text-gray-500">{{ $card['note'] }}</p>
                @else
                    <p class="mt-1 text-xs text-gray-500">No earlier sales to compare with</p>
                @endif
            </div>
        @endforeach
    </div>
</x-filament-widgets::widget>
