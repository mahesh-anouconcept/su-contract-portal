<x-filament-widgets::widget>
    <div class="su-card flex flex-col" data-test="sales-chart">
        <div class="flex flex-1 flex-col gap-4 p-5">
            <div class="flex flex-wrap items-center gap-3">
                <div class="min-w-0 flex-1">
                    <h2 class="su-h3">Sales over time</h2>
                    <p class="su-caption mt-0.5">{{ $caption }}</p>
                </div>
                <div class="flex items-center gap-3.5 text-xs leading-4 font-medium text-(--text-secondary)">
                    <span class="flex items-center gap-1.5"><span class="h-[3px] w-3 rounded-sm bg-(--brand-primary)"></span>This period</span>
                    <span class="flex items-center gap-1.5"><span class="h-[2px] w-3 rounded-sm bg-(--text-disabled)"></span>Prior period</span>
                </div>
            </div>

            <div class="relative min-h-[220px] flex-1" x-data="{ points: @js($points), active: null }">
                @foreach ($scale as $i => $label)
                    <div class="absolute inset-x-0 flex items-center gap-3" style="top: calc(10px + {{ $i }} * (100% - 28px) / {{ count($scale) - 1 }}); transform: translateY(-50%)">
                        <span class="su-caption w-9 shrink-0">{{ $label }}</span>
                        <span @class(['h-px flex-1', 'bg-(--border-subtle)' => ! $loop->last, 'bg-(--border-default)' => $loop->last])></span>
                    </div>
                @endforeach

                <div class="absolute top-[10px] right-0 bottom-[18px] left-12">
                    <svg class="absolute inset-0 size-full overflow-visible" viewBox="0 0 {{ $width }} {{ $height }}" preserveAspectRatio="none" aria-hidden="true">
                        <defs>
                            <linearGradient id="su-sales-fill" x1="0" y1="0" x2="0" y2="1">
                                <stop offset="0" stop-color="#242256" stop-opacity="0.16" />
                                <stop offset="1" stop-color="#242256" stop-opacity="0" />
                            </linearGradient>
                        </defs>
                        @if ($prior !== '')
                            <path d="{{ $prior }}" class="su-chart-line" stroke="#98a2b3" stroke-width="1.5" stroke-dasharray="4 4" />
                        @endif
                        <path d="{{ $line['area'] }}" fill="url(#su-sales-fill)" />
                        <path d="{{ $line['line'] }}" class="su-chart-line" stroke="#242256" stroke-width="2" />
                    </svg>

                    {{-- Hover: one invisible column per day; the dark tooltip names the date, sales and orders. --}}
                    <div class="absolute inset-0 flex" x-on:mouseleave="active = null">
                        <template x-for="(point, i) in points" :key="i">
                            <div class="h-full flex-1" x-on:mouseenter="active = i"></div>
                        </template>
                    </div>
                    <template x-if="active !== null">
                        <div>
                            <span class="pointer-events-none absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-(--brand-primary) bg-white" x-bind:style="`left: ${points[active].x}%; top: ${points[active].y}%`"></span>
                            <div class="su-tooltip" x-bind:style="`left: ${points[active].x}%; top: ${points[active].y}%`">
                                <p class="text-xs leading-4 font-medium text-(--text-disabled)" x-text="points[active].date"></p>
                                <p class="text-[13px] leading-[18px] font-medium text-white" x-text="points[active].text"></p>
                            </div>
                        </div>
                    </template>
                </div>

                <div class="absolute right-0 bottom-0 left-12 h-4">
                    @foreach ($ticks as $tick)
                        <span class="su-caption absolute whitespace-nowrap" style="left: {{ count($labels) > 1 ? round($tick / (count($labels) - 1) * 100, 3) : 50 }}%; transform: translateX({{ $loop->first ? '0' : ($loop->last ? '-100%' : '-50%') }})">{{ $labels[$tick] }}</span>
                    @endforeach
                </div>
            </div>
        </div>

        <dl class="flex flex-wrap border-t border-(--border-subtle) bg-(--bg-subtle) px-5 py-3" title="What each payer covered, GST included, net of refunds">
            @foreach ($payers as $payer)
                <div class="min-w-[120px] flex-1">
                    <dt class="su-caption">{{ $payer['label'] }}</dt>
                    <dd class="text-sm leading-5 font-medium text-(--text-primary)">{{ $payer['value'] }}</dd>
                </div>
            @endforeach
        </dl>
    </div>
</x-filament-widgets::widget>
