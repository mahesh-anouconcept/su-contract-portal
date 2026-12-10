{{-- A report as a plain table: heads and lines of text. Escaped output only. --}}
<div class="fi-section overflow-x-auto rounded-xl bg-white shadow-sm ring-1 ring-gray-950/5 dark:bg-gray-900 dark:ring-white/10">
    @if ($lines === [])
        <p class="p-6 text-sm text-gray-500 dark:text-gray-400">{{ $empty ?? 'Nothing to show.' }}</p>
    @else
        <table class="w-full divide-y divide-gray-200 text-start text-sm dark:divide-white/5">
            <thead>
                <tr class="text-gray-950 dark:text-white">
                    @foreach ($heads as $head)
                        <th class="px-4 py-3 text-start font-semibold">{{ $head }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/5">
                @foreach ($lines as $line)
                    <tr>
                        @foreach ($line as $cell)
                            <td class="px-4 py-3">{{ $cell }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
