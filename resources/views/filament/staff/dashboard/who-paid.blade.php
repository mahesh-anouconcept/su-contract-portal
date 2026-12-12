<x-filament-widgets::widget>
    <div class="su-card flex flex-col gap-4 p-5" data-test="who-paid">
        <div>
            <h2 class="su-h3">Who paid</h2>
            <p class="su-caption mt-0.5">Net of refunds, GST included</p>
        </div>
        <div class="flex flex-wrap items-center gap-6">
            <div class="relative size-[132px] shrink-0">
                <svg class="size-full -rotate-90" viewBox="0 0 42 42" aria-hidden="true">
                    <circle cx="21" cy="21" r="15.9155" fill="none" stroke="var(--bg-muted)" stroke-width="5.5" />
                    @foreach ($rows as $row)
                        @if ($row['arc'] > 0)
                            <circle cx="21" cy="21" r="15.9155" fill="none" stroke="{{ $row['colour'] }}" stroke-width="5.5" stroke-dasharray="{{ round($row['arc'], 3) }} {{ round(100 - $row['arc'], 3) }}" stroke-dashoffset="{{ round(-$row['start'], 3) }}" />
                        @endif
                    @endforeach
                </svg>
                <div class="absolute inset-0 flex flex-col items-center justify-center">
                    <span class="text-lg leading-[26px] font-semibold tracking-[-0.2px] text-(--text-primary)">{{ $total }}</span>
                    <span class="su-caption">{{ $days }} {{ $days === 1 ? 'day' : 'days' }}</span>
                </div>
            </div>
            <ul class="flex flex-col gap-2.5">
                @foreach ($rows as $row)
                    <li class="flex items-center gap-2" data-payer="{{ \Illuminate\Support\Str::slug($row['label']) }}">
                        <span class="size-2 shrink-0 rounded-full" style="background-color: {{ $row['colour'] }}" aria-hidden="true"></span>
                        <span>
                            <span class="su-small-strong block">{{ $row['label'] }}</span>
                            <span class="su-caption block">{{ $row['value'] }} · {{ $row['percent'] }}%</span>
                        </span>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
</x-filament-widgets::widget>
