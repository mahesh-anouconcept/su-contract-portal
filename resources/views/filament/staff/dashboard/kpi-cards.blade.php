<x-filament-widgets::widget>
    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-4" data-test="kpi-cards">
        @foreach ($cards as $card)
            <a href="{{ $card['url'] }}" class="su-card flex flex-col gap-2.5 p-5" data-kpi="{{ $card['key'] }}">
                <div class="flex items-center gap-1.5">
                    <p class="su-small flex-1">{{ $card['label'] }}</p>
                    <x-filament::icon icon="heroicon-m-ellipsis-horizontal" class="size-4 text-(--text-tertiary)" aria-hidden="true" />
                </div>
                <p class="text-[28px] leading-[34px] font-semibold tracking-[-0.6px] text-(--text-primary)">{{ $card['value'] }}</p>
                <div class="flex min-h-[22px] flex-wrap items-center gap-2">
                    @if ($card['change'] !== null)
                        @php($up = $card['change'] >= 0)
                        @php($good = ($card['good'] === 'up') === $up)
                        <span @class(['su-delta', 'su-tone-success' => $good, 'su-tone-danger' => ! $good]) data-change="{{ $card['change'] }}">
                            <x-filament::icon :icon="$up ? 'heroicon-m-arrow-trending-up' : 'heroicon-m-arrow-trending-down'" aria-hidden="true" />
                            <span class="sr-only">{{ $up ? 'Up' : 'Down' }}</span>{{ abs($card['change']) }}{{ $card['unit'] }}
                        </span>
                    @endif
                    <span class="su-caption">{{ $card['note'] }}</span>
                </div>
                @if ($card['spark'])
                    <svg class="block h-9 w-full" viewBox="0 0 {{ $sparkWidth }} {{ $sparkHeight }}" preserveAspectRatio="none" aria-hidden="true">
                        <defs>
                            <linearGradient id="su-spark-{{ $card['key'] }}" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0" stop-color="#242256" stop-opacity="0.14" />
                                <stop offset="1" stop-color="#242256" stop-opacity="0" />
                            </linearGradient>
                        </defs>
                        <path d="{{ $card['spark']['area'] }}" fill="url(#su-spark-{{ $card['key'] }})" />
                        <path d="{{ $card['spark']['line'] }}" class="su-spark-line" stroke="#242256" stroke-width="1.75" />
                    </svg>
                @else
                    <div class="h-9 border-b border-dashed border-(--border-default)" aria-hidden="true"></div>
                @endif
            </a>
        @endforeach
    </div>
</x-filament-widgets::widget>
