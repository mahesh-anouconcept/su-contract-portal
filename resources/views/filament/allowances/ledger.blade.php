{{-- A person's allowance ledger, newest first. Entries are never changed; corrections are new entries. Escaped output only. --}}
@if ($entries->isEmpty())
    <p class="text-sm text-gray-500 dark:text-gray-400">No allowance entries yet.</p>
@else
    <table class="w-full divide-y divide-gray-200 text-start text-sm dark:divide-white/5">
        <thead>
            <tr class="text-gray-950 dark:text-white">
                <th class="px-3 py-2 text-start font-semibold">Date</th>
                <th class="px-3 py-2 text-start font-semibold">Item</th>
                <th class="px-3 py-2 text-start font-semibold">What</th>
                <th class="px-3 py-2 text-end font-semibold">Change</th>
                <th class="px-3 py-2 text-start font-semibold">Details</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-200 dark:divide-white/5">
            @foreach ($entries as $entry)
                <tr>
                    <td class="px-3 py-2 whitespace-nowrap">{{ $entry->effective_on->format('j M Y') }}</td>
                    <td class="px-3 py-2">{{ $entry->account->group->name }}</td>
                    <td class="px-3 py-2">{{ \App\Models\AllowanceEntry::LABELS[$entry->type] ?? $entry->type }}</td>
                    <td class="px-3 py-2 text-end">{{ $entry->quantity > 0 ? '+'.$entry->quantity : $entry->quantity }}</td>
                    <td class="px-3 py-2 text-gray-500 dark:text-gray-400">
                        {{ $entry->reason }}
                        @if ($entry->requested_by) ({{ $entry->requested_by }}) @endif
                        @if ($entry->order_line_id) Order item {{ $entry->order_line_id }} @endif
                        @if ($entry->effective_until) Until {{ $entry->effective_until->format('j M Y') }} @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
