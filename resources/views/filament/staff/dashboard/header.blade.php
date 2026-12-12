<x-filament-widgets::widget>
    <div class="flex flex-wrap items-end justify-between gap-4 xl:flex-nowrap" data-test="dashboard-header" x-init="$el.closest('.fi-page')?.querySelector('.fi-header')?.classList.add('hidden')">
        <div>
            <h1 class="su-h1">{{ $greeting }}</h1>
            <p class="su-body mt-1">{{ $today }} &middot; {{ number_format($waiting) }} {{ $waiting === 1 ? 'thing needs' : 'things need' }} someone today. Every tile opens the matching list.</p>
        </div>
        {{-- A plain GET form: choosing a period or contract reloads the page, so every card reads the same values. --}}
        <form method="GET" class="flex flex-wrap items-center gap-2" x-data="{ range: @js($period->range) }">
            <label class="su-control">
                <x-filament::icon icon="heroicon-o-calendar" aria-hidden="true" />
                <span class="sr-only">Period</span>
                <select name="range" x-model="range" x-on:change="range === 'custom' || $el.form.requestSubmit()">
                    @foreach ($presets as $key => $label)
                        <option value="{{ $key }}" @selected($period->range === $key)>{{ $label }}{{ $period->range === $key && $key !== 'custom' ? ' · vs prior '.$period->days().' days' : '' }}</option>
                    @endforeach
                </select>
                <x-filament::icon icon="heroicon-m-chevron-down" aria-hidden="true" />
            </label>
            <label class="su-control" x-cloak x-show="range === 'custom'">
                <span class="text-(--text-tertiary)">From</span>
                <input type="date" name="from" value="{{ $from }}">
            </label>
            <label class="su-control" x-cloak x-show="range === 'custom'">
                <span class="text-(--text-tertiary)">To</span>
                <input type="date" name="to" value="{{ $to }}">
            </label>
            <label class="su-control">
                <x-filament::icon icon="heroicon-o-briefcase" aria-hidden="true" />
                <span class="sr-only">Contract</span>
                <select name="contract" x-on:change="$el.form.requestSubmit()">
                    <option value="">All contracts</option>
                    @foreach ($contracts as $slug => $name)
                        <option value="{{ $slug }}" @selected($chosenContract === $slug)>{{ $name }}</option>
                    @endforeach
                </select>
                <x-filament::icon icon="heroicon-m-chevron-down" aria-hidden="true" />
            </label>
            <button type="submit" class="su-control" x-cloak x-show="range === 'custom'">Apply</button>
            @if ($exportUrl)
                <a href="{{ $exportUrl }}" class="su-control" data-test="dashboard-export"><x-filament::icon icon="heroicon-o-arrow-down-tray" aria-hidden="true" />Export</a>
            @endif
        </form>
    </div>
</x-filament-widgets::widget>
