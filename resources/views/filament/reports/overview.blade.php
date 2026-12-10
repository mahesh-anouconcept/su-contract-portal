{{-- A page of figure tiles and small tables. Escaped output only. --}}
<div class="grid gap-6">
    @if ($tiles !== [])
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($tiles as [$label, $value])
                <div class="rounded-xl bg-white p-4 shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
                    <p class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-950 dark:text-white">{{ $value }}</p>
                </div>
            @endforeach
        </div>
    @endif

    @foreach ($sections as $section)
        <div>
            <h3 class="mb-2 text-base font-semibold text-gray-950 dark:text-white">{{ $section['title'] }}</h3>
            @include('filament.reports.lines', ['heads' => $section['heads'], 'lines' => $section['lines'], 'empty' => $section['empty'] ?? 'Nothing to show.'])
        </div>
    @endforeach
</div>
