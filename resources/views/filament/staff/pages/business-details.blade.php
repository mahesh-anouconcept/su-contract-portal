{{-- Our own details, as printed on tax invoices. Escaped output only. --}}
<x-filament-panels::page>
    <div class="space-y-4 text-sm text-gray-950 dark:text-white">
        @if ($details === null)
            <p class="text-gray-500 dark:text-gray-400">Not set yet. Invoices can’t be sent until these are filled in.</p>
        @else
            <dl class="grid grid-cols-1 gap-3 md:grid-cols-2">
                <div><dt class="text-gray-500 dark:text-gray-400">Legal name</dt><dd class="font-medium">{{ $details->legal_name }}</dd></div>
                <div><dt class="text-gray-500 dark:text-gray-400">ABN</dt><dd class="font-medium">{{ $details->abn }}</dd></div>
                <div><dt class="text-gray-500 dark:text-gray-400">Address</dt><dd class="font-medium">{{ $details->address }}</dd></div>
                <div><dt class="text-gray-500 dark:text-gray-400">Email</dt><dd class="font-medium">{{ $details->email }}</dd></div>
                <div><dt class="text-gray-500 dark:text-gray-400">Phone</dt><dd class="font-medium">{{ $details->phone ?? '—' }}</dd></div>
                <div><dt class="text-gray-500 dark:text-gray-400">How to pay</dt><dd class="font-medium">{{ $details->payment_details ?? '—' }}</dd></div>
            </dl>
        @endif
        <p class="text-xs text-gray-500 dark:text-gray-400">A change never alters an invoice that was already sent: each keeps the details it was sent with.</p>
    </div>
</x-filament-panels::page>
