<x-filament-widgets::widget>
    <div class="su-card" data-test="latest-orders">
        @include('filament.staff.dashboard.card-head', ['title' => 'Latest orders', 'caption' => 'Newest first', 'link' => $all, 'linkLabel' => 'All orders'])
        <ul>
            @forelse ($rows as $row)
                <li class="su-row flex items-center gap-3 px-5 py-2.5">
                    <span class="min-w-0 flex-1">
                        <span class="block truncate"><a href="{{ $row['url'] }}" class="su-link">{{ $row['number'] }}</a> <span class="su-small-strong">{{ $row['contract'] }}</span></span>
                        <span class="su-caption block truncate">{{ $row['person'] }}</span>
                    </span>
                    <span class="flex shrink-0 flex-col items-end gap-1">
                        <span class="su-small-strong">{{ $row['total'] }}</span>
                        <span class="su-pill su-tone-{{ match ($row['state']->color()) { 'success' => 'success', 'warning' => 'warning', 'danger' => 'danger', 'info' => 'info', 'primary' => 'teal', default => 'neutral' } }}">{{ $row['state']->label() }}</span>
                    </span>
                </li>
            @empty
                <li class="su-small px-5 py-6 text-center">No orders yet.</li>
            @endforelse
        </ul>
    </div>
</x-filament-widgets::widget>
