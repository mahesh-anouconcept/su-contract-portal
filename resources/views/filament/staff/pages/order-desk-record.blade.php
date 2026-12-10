{{-- One order for staff: where it is, who pays, delivery and billing dates, history and refunds. Escaped output only. --}}
<x-filament-panels::page>
    <div class="space-y-6 text-sm text-gray-950 dark:text-white">
        <dl class="grid grid-cols-2 gap-2 md:grid-cols-4">
            <div><dt class="text-gray-500 dark:text-gray-400">Contract</dt><dd class="font-medium">{{ $contractName }}</dd></div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Delivered</dt>
                <dd class="font-medium">{{ $billable->deliveredLabel() !== '' ? $billable->deliveredLabel() : '—' }}</dd>
                @if ($billable->deliveredLabel() !== '')
                    <dd class="text-xs text-gray-500 dark:text-gray-400">When the portal recorded delivery, not the carrier’s time</dd>
                @endif
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Billable from</dt>
                <dd class="font-medium">{{ $billable->label() !== '' ? $billable->label() : '—' }}</dd>
                <dd class="text-xs text-gray-500 dark:text-gray-400">Employer-paid items only</dd>
            </div>
            <div><dt class="text-gray-500 dark:text-gray-400">Billing cycle</dt><dd class="font-medium">{{ $billable->cycleDays === null ? 'Not set' : $billable->cycleDays.' days' }}</dd></div>
        </dl>

        @include('filament.orders.summary', ['summary' => $summary])

        @include('filament.orders.shipping', ['shipping' => $shipping])

        <div>
            <h3 class="mb-1 font-semibold">Refunds</h3>
            @if ($refunds->isEmpty())
                <p class="text-gray-500 dark:text-gray-400">No refunds on this order.</p>
            @else
                <ul class="space-y-1">
                    @foreach ($refunds as $refund)
                        <li>
                            Refund #{{ $refund->id }}: {{ \App\Lunar\Staff\Cents::format($refund->amount_cents) }}, {{ $refund->status->value }}
                            @if ($refund->alternative_refund_reference !== null)
                                (repaid another way: {{ $refund->alternative_refund_reference }})
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</x-filament-panels::page>
