{{-- What is still owed on sent invoices, by how late it is. Cents are whole numbers from the server. --}}
<div class="mb-4 grid grid-cols-2 gap-3 md:grid-cols-5" data-test="invoice-ageing">
    @foreach ($buckets as $key => $bucket)
        <div class="rounded-xl border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-gray-900" data-bucket="{{ $key }}">
            <p class="text-xs text-gray-500">{{ $bucket['label'] }}</p>
            <p class="text-lg font-semibold text-gray-900 dark:text-white">{{ \App\Lunar\Staff\Cents::format($bucket['cents']) }}</p>
            <p class="text-xs text-gray-500">{{ $bucket['count'] }} {{ \Illuminate\Support\Str::plural('invoice', $bucket['count']) }}</p>
        </div>
    @endforeach
</div>
