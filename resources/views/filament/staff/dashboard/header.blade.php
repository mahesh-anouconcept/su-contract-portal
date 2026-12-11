<x-filament-widgets::widget>
    <div class="flex flex-wrap items-end justify-between gap-4" data-test="dashboard-header" x-init="$el.closest('.fi-page')?.querySelector('.fi-header')?.classList.add('hidden')">
        <div>
            <h1 class="text-2xl font-semibold text-gray-900 dark:text-white">{{ $greeting }}</h1>
            <p class="text-sm text-gray-500">{{ $today }} &middot; Showing {{ $period->label() }}</p>
        </div>
        <form method="GET" class="flex flex-wrap items-end gap-2" x-data="{ range: @js($period->range) }">
            <label class="text-xs text-gray-500">Period
                <select name="range" x-model="range" class="fi-input mt-1 block rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-900">
                    @foreach ($presets as $key => $label)
                        <option value="{{ $key }}" @selected($period->range === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            <label class="text-xs text-gray-500" x-show="range === 'custom'">From
                <input type="date" name="from" value="{{ $from }}" class="mt-1 block rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-900">
            </label>
            <label class="text-xs text-gray-500" x-show="range === 'custom'">To
                <input type="date" name="to" value="{{ $to }}" class="mt-1 block rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-900">
            </label>
            <label class="text-xs text-gray-500">Contract
                <select name="contract" class="mt-1 block rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-gray-900">
                    <option value="">All contracts</option>
                    @foreach ($contracts as $id => $name)
                        <option value="{{ $id }}" @selected($period->contractId === (int) $id)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="rounded-lg bg-primary-600 px-3 py-2 text-sm font-medium text-white hover:bg-primary-500">Apply</button>
        </form>
    </div>
</x-filament-widgets::widget>
