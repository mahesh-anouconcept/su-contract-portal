{{-- One invoice or adjustment note for staff: figures, lines by order, payments, adjustments. Escaped output only. --}}
<x-filament-panels::page>
    <div class="space-y-6 text-sm text-gray-950 dark:text-white">
        <dl class="grid grid-cols-2 gap-2 md:grid-cols-4">
            <div><dt class="text-gray-500 dark:text-gray-400">Type</dt><dd class="font-medium">{{ $invoice->title() }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Number</dt><dd class="font-medium">{{ $invoice->number ?? 'Draft (no number yet)' }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Status</dt><dd class="font-medium">{{ $status }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Billing day</dt><dd class="font-medium">{{ $invoice->billing_day->format('j M Y') }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">To</dt><dd class="font-medium">{{ $invoice->buyer_name }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Sent to</dt><dd class="font-medium">{{ $invoice->recipient_name }} {{ $invoice->recipient_email }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Issued</dt><dd class="font-medium">{{ $invoice->issued_on?->format('j M Y') ?? '—' }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Due</dt><dd class="font-medium">{{ $invoice->due_on?->format('j M Y') ?? '—' }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Total (GST included)</dt><dd class="font-medium">{{ \App\Lunar\Staff\Cents::format($invoice->total_cents) }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">GST inside</dt><dd class="font-medium">{{ \App\Lunar\Staff\Cents::format($invoice->gst_cents) }}</dd></div>
            @unless ($invoice->isCreditNote())
                <div><dt class="text-gray-500 dark:text-gray-400">Paid</dt><dd class="font-medium">{{ \App\Lunar\Staff\Cents::format($paid) }}</dd></div>
                <div><dt class="text-gray-500 dark:text-gray-400">Still owed</dt><dd class="font-medium">{{ \App\Lunar\Staff\Cents::format($balance) }}</dd></div>
            @endunless
            @if ($cites !== null)
                <div><dt class="text-gray-500 dark:text-gray-400">Adjusts invoice</dt><dd class="font-medium">{{ $cites->number }} ({{ $invoice->credit_reason === 'void' ? 'voided' : 'returned items' }})</dd></div>
            @endif
            @if ($invoice->status === 'void')
                <div class="col-span-2"><dt class="text-gray-500 dark:text-gray-400">Voided because</dt><dd class="font-medium">{{ $invoice->void_reason }}{{ $invoice->do_not_bill_again ? ' (written off, not billed again)' : '' }}</dd></div>
            @endif
        </dl>

        <div>
            <h3 class="mb-1 font-semibold">Lines, by order</h3>
            @forelse ($lines as $orderId => $orderLines)
                <p class="mt-2 font-medium">Order #{{ $orderId }}</p>
                <ul class="space-y-1">
                    @foreach ($orderLines as $line)
                        <li>{{ $line->description }}: {{ $line->units }} × {{ \App\Lunar\Staff\Cents::format($line->unit_price_cents) }} = {{ \App\Lunar\Staff\Cents::format($line->total_cents) }} (GST {{ \App\Lunar\Staff\Cents::format($line->gst_cents) }})</li>
                    @endforeach
                </ul>
            @empty
                <p class="text-gray-500 dark:text-gray-400">No lines.</p>
            @endforelse
        </div>

        @unless ($invoice->isCreditNote())
            <div>
                <h3 class="mb-1 font-semibold">Payments</h3>
                @forelse ($payments as $payment)
                    <p>{{ $payment->kind === 'payment' ? 'Payment' : 'Reversal' }} of {{ \App\Lunar\Staff\Cents::format($payment->amount_cents) }} on {{ $payment->paid_on->format('j M Y') }}{{ $payment->reference ? ', ref '.$payment->reference : '' }}{{ $payment->note ? ' ('.$payment->note.')' : '' }}, recorded by {{ $payment->recorded_by_label }}</p>
                @empty
                    <p class="text-gray-500 dark:text-gray-400">No payments yet.</p>
                @endforelse
            </div>

            @if ($notes->isNotEmpty())
                <div>
                    <h3 class="mb-1 font-semibold">Adjustment notes</h3>
                    @foreach ($notes as $note)
                        <p>{{ $note->number }}: {{ \App\Lunar\Staff\Cents::format($note->total_cents) }} ({{ $note->credit_reason === 'void' ? 'voided' : 'returned items' }}), issued {{ $note->issued_on?->format('j M Y') }}</p>
                    @endforeach
                </div>
            @endif
        @endunless
    </div>
</x-filament-panels::page>
