<x-filament-widgets::widget>
    <div class="su-card" data-test="needs-attention">
        @include('filament.staff.dashboard.card-head', ['title' => 'Needs attention', 'caption' => 'Oldest first. Click to open the filtered list.'])
        <ul>
            @foreach ($tiles as $tile)
                <li class="su-row">
                    <a href="{{ $tile['url'] }}" class="flex items-center gap-3 px-5 py-[12.5px] hover:bg-(--bg-subtle)" data-tile="{{ $tile['key'] }}">
                        <span class="su-tile su-tone-{{ $tile['tone'] }}"><x-filament::icon :icon="$tile['icon']" aria-hidden="true" /></span>
                        <span class="min-w-0 flex-1">
                            <span class="su-small-strong block truncate">{{ $tile['label'] }}</span>
                            <span class="su-caption block truncate">{{ $tile['note'] }}</span>
                        </span>
                        <span class="su-h3" data-count>{{ number_format($tile['count']) }}</span>
                        <x-filament::icon icon="heroicon-m-chevron-right" class="size-4 text-(--text-disabled)" aria-hidden="true" />
                    </a>
                </li>
            @endforeach
        </ul>
    </div>
</x-filament-widgets::widget>
