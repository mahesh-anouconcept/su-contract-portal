{{-- What happened for each person in a bulk order. Escaped output only. --}}
@if ($results !== [])
    <div class="space-y-2 text-sm text-gray-950 dark:text-white">
        <h3 class="text-base font-semibold">Results</h3>
        <ul class="divide-y divide-gray-200 dark:divide-white/5">
            @foreach ($results as $result)
                <li class="flex items-center justify-between gap-4 py-2">
                    <span class="font-medium">{{ $result['wearer'] }}</span>
                    <span class="{{ $result['ok'] ? 'text-success-600' : 'text-danger-600' }}">
                        {{ $result['message'] }}@if ($result['order_id'] !== null) (order #{{ $result['order_id'] }})@endif
                        @if ($result['needs_payment'])
                            <a class="underline" href="{{ \App\Filament\Client\Pages\OrderConfirmationPage::getUrl(['orderId' => $result['order_id']]) }}">Pay now</a>
                        @endif
                    </span>
                </li>
            @endforeach
        </ul>
    </div>
@endif
