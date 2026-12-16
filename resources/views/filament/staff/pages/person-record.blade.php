{{-- One person for staff: where they are, their orders, and links to their addresses and allowances. Escaped output only. --}}
<x-filament-panels::page>
    <div class="space-y-6 text-sm text-gray-950 dark:text-white">
        <dl class="grid grid-cols-2 gap-2 md:grid-cols-4">
            <div><dt class="text-gray-500 dark:text-gray-400">Name</dt><dd class="font-medium">{{ $person->user->name }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Email</dt><dd class="font-medium">{{ $person->is_recipient ? 'Does not sign in' : $person->user->email }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Contract</dt><dd class="font-medium">{{ $person->contract->name }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Branch</dt><dd class="font-medium">{{ $person->account->name }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Role</dt><dd class="font-medium">{{ $person->role?->name ?? 'Main admin' }}</dd></div>
            <div><dt class="text-gray-500 dark:text-gray-400">Status</dt><dd class="font-medium">{{ $status }}</dd></div>
        </dl>

        @if ($detailLines !== [])
            <dl class="grid grid-cols-2 gap-2 md:grid-cols-4" data-test="person-details">
                @foreach ($detailLines as $line)
                    <div><dt class="text-gray-500 dark:text-gray-400">{{ $line['label'] }}</dt><dd class="font-medium">{{ $line['value'] }}</dd></div>
                @endforeach
            </dl>
        @endif

        @if ($warehouseOrders->isNotEmpty())
            <div class="rounded-lg border border-warning-300 p-3">
                <p class="font-semibold">Orders already with the warehouse</p>
                <p class="text-gray-500 dark:text-gray-400">This person has left. These orders were not cancelled. Decide for each whether to let it ship or cancel it.</p>
                <ul class="mt-1 space-y-1">
                    @foreach ($warehouseOrders as $order)
                        <li>
                            @if ($orderUrl($order->order_id) !== null)<a href="{{ $orderUrl($order->order_id) }}" class="font-medium text-primary-600 hover:underline">Order #{{ $order->order_id }}</a>@else{{ 'Order #'.$order->order_id }}@endif: {{ $order->state->label() }}
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($addressesUrl !== null || $allowancesUrl !== null)
            <div class="flex gap-4">
                @if ($addressesUrl !== null)
                    <a href="{{ $addressesUrl }}" class="font-medium text-primary-600 hover:underline">Addresses</a>
                @endif
                @if ($allowancesUrl !== null)
                    <a href="{{ $allowancesUrl }}" class="font-medium text-primary-600 hover:underline">Allowance</a>
                @endif
            </div>
        @endif

        <div data-test="acting-sessions">
            <h3 class="mb-1 font-semibold">Acting on behalf</h3>
            <p class="text-gray-500 dark:text-gray-400">Last 90 days</p>
            @if ($actingSessions->isEmpty())
                <p class="mt-1 text-gray-500 dark:text-gray-400">No acting sessions yet.</p>
            @else
                <ul class="mt-1 space-y-1">
                    @foreach ($actingSessions as $acting)
                        <li><a href="{{ $sessionUrl($acting->id) }}" class="font-medium text-primary-600 hover:underline">{{ $acting->started_at->copy()->timezone('Australia/Sydney')->format('d/m/Y g:i a') }}</a> · {{ trim($acting->staff->first_name.' '.$acting->staff->last_name) }}</li>
                    @endforeach
                </ul>
            @endif
        </div>

        <div>
            <h3 class="mb-1 font-semibold">Orders for this person</h3>
            @if ($orders->isEmpty())
                <p class="text-gray-500 dark:text-gray-400">No orders yet.</p>
            @else
                <ul class="space-y-1">
                    @foreach ($orders as $order)
                        <li>
                            @if ($orderUrl($order->order_id) !== null)<a href="{{ $orderUrl($order->order_id) }}" class="font-medium text-primary-600 hover:underline">Order #{{ $order->order_id }}</a>@else{{ 'Order #'.$order->order_id }}@endif: {{ $order->state->label() }}, employer pays {{ $dollars($order->employer_total_cents) }}, card {{ $dollars($order->card_total_cents) }}
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</x-filament-panels::page>
