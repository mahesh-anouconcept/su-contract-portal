{{-- Spend by branch and month. Escaped output only. --}}
@php($spendRows = $this->rows())
<div class="overflow-x-auto text-sm text-gray-950 dark:text-white">
    @if ($spendRows === [])
        <p class="py-6 text-gray-500 dark:text-gray-400">No orders in this period.</p>
    @else
        <table class="w-full divide-y divide-gray-200 text-start dark:divide-white/5">
            <thead>
                <tr>
                    @foreach (\App\Orders\SpendReport::HEADINGS as $heading)
                        <th @class(['px-2 py-2 font-semibold', 'text-start' => $loop->index < 2, 'text-end' => $loop->index >= 2])>{{ $heading }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 dark:divide-white/5">
                @foreach ($spendRows as $row)
                    <tr>
                        @foreach (\App\Orders\SpendReport::cells($row, false) as $cell)
                            <td @class(['px-2 py-2', 'text-end' => $loop->index >= 2])>{{ $cell }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
