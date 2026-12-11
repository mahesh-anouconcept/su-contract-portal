<x-filament-widgets::widget>
    <div class="su-card" data-test="top-products">
        @include('filament.staff.dashboard.card-head', ['title' => 'Top products', 'caption' => 'Units in the period'])
        <ul class="pb-2">
            @forelse ($rows as $row)
                <li class="flex items-center gap-2.5 px-5 py-2">
                    <span class="su-tile bg-(--bg-muted) text-(--text-tertiary)" aria-hidden="true"><x-filament::icon icon="heroicon-o-tag" /></span>
                    <span class="min-w-0 flex-1">
                        <span class="su-small-strong block truncate">{{ $row['name'] }}</span>
                        @if ($row['option'])<span class="su-caption block truncate">{{ $row['option'] }}</span>@endif
                    </span>
                    <span class="su-small-strong">{{ number_format($row['units']) }}</span>
                </li>
            @empty
                <li class="su-small px-5 py-6 text-center">No products ordered in this period.</li>
            @endforelse
        </ul>
    </div>
</x-filament-widgets::widget>
