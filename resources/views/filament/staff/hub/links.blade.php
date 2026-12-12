<div class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm dark:border-white/10 dark:bg-gray-900" data-test="hub-links">
    <p class="text-sm text-gray-700 dark:text-gray-300">{{ $text }}</p>
    <div class="mt-4 flex flex-wrap gap-2">
        @foreach ($items as [$label, $url])
            <x-filament::button tag="a" :href="$url" color="gray">{{ $label }}</x-filament::button>
        @endforeach
    </div>

    @if ($versions !== null)
        <ul class="mt-6 divide-y divide-gray-100 dark:divide-white/5" data-test="hub-versions">
            @forelse ($versions as $version)
                <li class="flex items-center justify-between gap-3 py-2 text-sm">
                    <span class="font-medium text-gray-900 dark:text-white">Version {{ $version->number }}
                        @if ($version->id === $liveId)
                            <span class="ml-2 rounded-full bg-green-50 px-2 py-0.5 text-xs text-green-700">Live</span>
                        @endif
                    </span>
                    <span class="text-gray-500">
                        Starts {{ $version->effective_from->timezone('Australia/Sydney')->format('d/m/Y') }}
                        · published {{ $version->published_at?->timezone('Australia/Sydney')->format('d/m/Y') }} by {{ $version->publisher->full_name ?? 'unknown' }}
                    </span>
                    @if ($canRollBack && $version->id !== $liveId)
                        <x-filament::button size="sm" color="gray" icon="heroicon-m-arrow-uturn-left" wire:click="mountAction('rollBackVersion', { version: {{ $version->id }} })" data-test="roll-back-{{ $version->number }}">Roll back to this version</x-filament::button>
                    @endif
                </li>
            @empty
                <li class="py-2 text-sm text-gray-500">No version published yet. Publish one from the rules.</li>
            @endforelse
        </ul>
    @endif
</div>
