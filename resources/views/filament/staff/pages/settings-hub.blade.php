<x-filament-panels::page>
    <p class="su-body -mt-4 mb-1">Set-up and records that are not part of the daily work.</p>
    <ul class="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3" data-test="settings-cards">
        @foreach ($cards as $card)
            <li>
                <a href="{{ $card['url'] }}" class="su-card flex items-start gap-3 p-5 hover:bg-(--bg-subtle)" data-card="{{ $card['title'] }}">
                    <span class="su-tile su-tone-neutral">{{ \App\Support\StaffIcon::svg($card['icon'], 16) }}</span>
                    <span class="min-w-0 flex-1">
                        <span class="su-small-strong block">{{ $card['title'] }}</span>
                        <span class="su-caption mt-0.5 block">{{ $card['text'] }}</span>
                    </span>
                    {{ \App\Support\StaffIcon::svg('chevron-right', 16) }}
                </a>
            </li>
        @endforeach
    </ul>
</x-filament-panels::page>
