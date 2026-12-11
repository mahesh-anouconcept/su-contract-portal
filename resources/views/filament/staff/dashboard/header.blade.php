<x-filament-widgets::widget>
    <div class="flex flex-wrap items-end justify-between gap-4" data-test="dashboard-header" x-init="$el.closest('.fi-page')?.querySelector('.fi-header')?.classList.add('hidden')">
        <div>
            <h1 class="su-h1">{{ $greeting }}</h1>
            <p class="su-body mt-1">{{ $today }} &middot; Showing {{ $period->label() }}</p>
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
                    @foreach ($contracts as $id => $name)
                        <option value="{{ $id }}" @selected($period->contractId === (int) $id)>{{ $name }}</option>
                    @endforeach
                </select>
                <x-filament::icon icon="heroicon-m-chevron-down" aria-hidden="true" />
            </label>
            <button type="submit" class="su-control" x-cloak x-show="range === 'custom'">Apply</button>
        </form>
    </div>
</x-filament-widgets::widget>
