<x-filament-widgets::widget>
    <div class="su-card" data-test="latest-orders">
        @include('filament.staff.dashboard.card-head', ['title' => 'Latest orders', 'caption' => 'Newest first', 'link' => $all, 'linkLabel' => 'All orders'])
        <ul>
            @forelse ($rows as $row)
                <li class="su-row flex items-center gap-3 px-5 py-2.5">
                    <a href="{{ $row['url'] }}" class="su-link w-12 shrink-0">{{ $row['number'] }}</a>
                    <span class="min-w-0 flex-1">
                        <span class="su-small-strong block truncate">{{ $row['contract'] }}</span>
                        <span class="su-caption block truncate">{{ $row['person'] }}</span>
                    </span>
                    <span class="su-pill su-tone-{{ match ($row['state']->color()) { 'success' => 'success', 'warning' => 'warning', 'danger' => 'danger', 'info' => 'info', 'primary' => 'teal', default => 'neutral' } }}">{{ $row['state']->label() }}</span>
                    <span class="su-small-strong w-16 shrink-0 text-right">{{ $row['total'] }}</span>
                </li>
            @empty
                <li class="su-small px-5 py-6 text-center">No orders yet.</li>
            @endforelse
        </ul>
    </div>
</x-filament-widgets::widget>
