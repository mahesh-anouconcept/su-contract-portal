{{-- The printable packing slip of one order. No prices. Escaped output only. --}}
<x-filament-panels::page>
    @foreach ($slips as $slip)
    <div style="height:auto" class="su-card mx-auto flex w-full max-w-3xl flex-col gap-5 p-8 print:break-after-page text-sm text-[#101828] print:border-0 print:shadow-none" data-test="packing-slip">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h2 class="text-xl font-semibold">Packing slip</h2>
                <p class="text-[#475467]">Order #{{ $slip['order_id'] }} · {{ $slip['contract'] }} · placed {{ $slip['placed_on'] }}</p>
            </div>
            <button type="button" onclick="window.print()" class="print:hidden rounded-lg bg-[#eef0f3] px-3 py-1.5 text-sm font-medium text-[#344054] hover:bg-[#e4e7ec]">Print</button>
        </div>
        <div class="grid grid-cols-2 gap-6">
            <div>
                <p class="font-semibold">Ship to</p>
                @forelse ($slip['ship_to'] as $part)<p>{{ $part }}</p>@empty<p class="text-[#667085]">No delivery address on this order.</p>@endforelse
            </div>
            <div>
                <p class="font-semibold">For</p>
                <p>{{ $slip['person'] }}</p>
                @if ($slip['placed_by'] !== $slip['person'])<p class="text-[#667085]">Placed by {{ $slip['placed_by'] }}</p>@endif
                @foreach ($slip['fields'] as $field)<p><span class="text-[#667085]">{{ $field['label'] }}:</span> {{ $field['value'] }}</p>@endforeach
            </div>
        </div>
        <table class="w-full">
            <thead><tr class="border-b-2 border-[#101828] text-left"><th class="w-8 py-2"></th><th class="py-2">Item</th><th class="w-16 py-2 text-right">Qty</th></tr></thead>
            <tbody>
                @foreach ($slip['lines'] as $line)
                    <tr class="border-b border-[#d0d5dd]"><td class="py-2"><span class="inline-block size-3 border border-[#101828]"></span></td><td class="py-2">{{ $line['label'] }}</td><td class="py-2 text-right">{{ $line['quantity'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>
    @endforeach
</x-filament-panels::page>
