{{-- Saved-view tabs for a staff inbox. Each is one named query; the count badge is the number of rows it opens. --}}
<nav class="mb-4 flex flex-wrap gap-1 border-b border-gray-200 dark:border-white/10" aria-label="Saved views" data-test="inbox-tabs">
    @foreach ($tabs as $tab)
        <button
            type="button"
            wire:click="setInboxTab('{{ $tab['key'] }}')"
            @class([
                '-mb-px flex items-center gap-2 border-b-2 px-3 py-2 text-sm font-medium transition',
                'border-primary-600 text-primary-700 dark:text-primary-400' => $active === $tab['key'],
                'border-transparent text-gray-600 hover:text-gray-900 dark:text-gray-400' => $active !== $tab['key'],
            ])
            @if ($active === $tab['key']) aria-current="page" @endif
        >
            {{ $tab['label'] }}
            @if ($tab['count'] !== null)
                <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-700 dark:bg-white/10 dark:text-gray-300">{{ number_format($tab['count']) }}</span>
            @endif
        </button>
    @endforeach
    @foreach ($links as $link)
        <a href="{{ $link['url'] }}" class="-mb-px flex items-center gap-2 border-b-2 border-transparent px-3 py-2 text-sm font-medium text-gray-600 hover:text-gray-900 dark:text-gray-400">
            {{ $link['label'] }}
        </a>
    @endforeach
</nav>
