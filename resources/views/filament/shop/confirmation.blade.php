{{-- Order confirmation and order page, Figma 30:588. Every value is plain text; Blade escapes it. --}}
@php
    $waitingForPayment = $state === \App\Enums\OrderState::AwaitingPayment;
    $stateTone = ['awaiting_payment' => 'bg-[#fff7e6] text-[#a15c07]', 'awaiting_approval' => 'bg-[#fff7e6] text-[#a15c07]', 'cancelled' => 'bg-[#fdecec] text-[#b42323]', 'rejected' => 'bg-[#fdecec] text-[#b42323]'][$state->value] ?? ($state === \App\Enums\OrderState::Delivered ? 'bg-[#ecf8ef] text-[#1f7a42]' : 'bg-[#eef0f3] text-[#344054]');
@endphp
<div class="sf flex flex-col gap-6 text-sm text-[#0e1726]" data-test="client-order">
    <a href="{{ $ordersUrl }}" class="inline-flex items-center gap-1.5 text-[13px] font-medium text-[#2451c2]" data-test="order-back"><x-filament::icon icon="heroicon-m-arrow-left" class="size-3.5" />My orders</a>

    <div class="flex flex-col gap-1">
        <div class="flex flex-wrap items-center gap-2.5">
            <h1 class="text-2xl font-semibold tracking-tight text-[#0e1726]">Order #{{ $summary['order_id'] }}</h1>
            <span class="inline-flex items-center rounded-full px-2 py-0.5 text-xs font-medium {{ $stateTone }}" data-test="order-state">{{ $summary['state'] }}</span>
        </div>
        <p class="text-[13px] text-[#475467]">Placed {{ $placed }}@if ($summary['buyer'] !== $summary['wearer']) · for {{ $summary['wearer'] }}, placed by {{ $summary['buyer'] }}@endif</p>
    </div>

    @if ($waitingForPayment)
        <div class="sf-banner sf-banner--pay" role="status" wire:poll.5s style="display:flex;justify-content:space-between;gap:1rem;align-items:center;flex-wrap:wrap">
            <span><strong>You still need to pay {{ $summary['card_total'] }} by card.</strong> Your order is held until then.</span>
            @if ($paymentReceived)
                <span>Payment received, confirming…</span>
            @elseif ($canPay && $clientSecret === null)
                <button type="button" class="sf-btn" wire:click="preparePayment">Pay now</button>
            @elseif (! $isBuyer)
                <span>Only the person who placed the order can pay.</span>
            @elseif (! $canPay)
                <span>Card payment isn’t open yet. We’ll tell you when it is.</span>
            @endif
        </div>
        @if ($clientSecret !== null)
            <section class="sf-card" aria-label="Pay by card">
                <h2 class="sf-h2" style="margin-bottom:.5rem">Pay by card</h2>
                <form id="sf-pay-form" style="display:grid;gap:1rem;max-width:32rem">
                    <div id="sf-payment-element" wire:ignore></div>
                    <p id="sf-pay-error" role="alert" style="color:#b42318;margin:0"></p>
                    <button type="submit" class="sf-btn" id="sf-pay-button">Pay {{ $summary['card_total'] }}</button>
                </form>
            </section>
        @endif
    @endif

    @if ($waitingForPayment)
        @assets
        <script src="https://js.stripe.com/v3/"></script>
        @endassets

        @script
        <script>
            // Stripe's card form mounts when preparePayment() dispatches "card-form-ready" with the one-time secret.
            // Livewire does not run plain scripts that arrive in an update, so this block is on the page from the first render.
            var mounted = false;
            $wire.on('card-form-ready', function (event) {
                if (mounted) {
                    return;
                }
                mounted = true;
                setTimeout(function () {
                    var stripe = Stripe(@js($publishableKey));
                    var elements = stripe.elements({ clientSecret: event.secret });
                    elements.create('payment').mount('#sf-payment-element');
                    document.getElementById('sf-pay-form').addEventListener('submit', function (submitEvent) {
                        submitEvent.preventDefault();
                        var button = document.getElementById('sf-pay-button');
                        button.disabled = true;
                        stripe.confirmPayment({ elements: elements, confirmParams: { return_url: @js($returnUrl) } }).then(function (result) {
                            if (result.error) {
                                document.getElementById('sf-pay-error').textContent = result.error.message;
                                button.disabled = false;
                            }
                        });
                    });
                }, 0);
            });
        </script>
        @endscript
    @endif

    <div class="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_380px]">
        <div class="flex min-w-0 flex-col gap-5">
            <section class="overflow-hidden rounded-xl border border-[#e4e7ec] bg-white" aria-label="Items" data-test="order-items">
                <h2 class="px-5 pb-3 pt-4 text-[15px] font-semibold tracking-tight">Items · {{ count($summary['lines']) }}</h2>
                @foreach ($summary['lines'] as $line)
                    <div class="flex items-center gap-3.5 border-t border-[#eef0f3] px-5 py-3" data-test="order-line">
                        <span class="flex size-12 shrink-0 items-center justify-center rounded-lg bg-[#fbfbfc] text-[#667085]"><x-filament::icon icon="heroicon-o-cube" class="size-5" /></span>
                        <div class="min-w-0 flex-1">
                            <p class="text-[13px] font-medium">{{ $line['label'] }}</p>
                            <p class="text-xs font-medium text-[#667085]">{{ $line['allowance'] ?? ($line['payer'] === 'Employer' ? 'Paid by your employer' : 'Paid by card') }}</p>
                        </div>
                        <span class="text-[13px] text-[#475467]">Qty {{ $line['quantity'] }}</span>
                        <span class="text-[13px] font-medium">{{ $line['total'] }}</span>
                    </div>
                @endforeach
            </section>

            @include('filament.comments.thread', $comments)
        </div>

        <aside class="flex flex-col gap-5">
            <section class="flex flex-col gap-3.5 rounded-xl border border-[#e4e7ec] bg-white p-5" aria-label="Progress" data-test="order-progress">
                <h2 class="text-[15px] font-semibold tracking-tight">Progress</h2>
                @forelse (array_reverse($summary['trail']) as $event)
                    <div class="flex items-start gap-2.5">
                        <x-filament::icon icon="heroicon-o-check-circle" class="size-[18px] shrink-0 text-[#1f9d55]" />
                        <div class="min-w-0"><p class="text-[13px] font-medium">{{ preg_match('/^.+? to (.+?)(?:: .*)?$/', $event['text'], $moved) === 1 ? 'Moved to '.$moved[1] : $event['text'] }}</p><p class="text-xs font-medium text-[#667085]">{{ $event['when'] }}</p></div>
                    </div>
                @empty
                    <p class="text-[13px] text-[#475467]">Nothing has happened to this order yet.</p>
                @endforelse
            </section>

            <section class="flex flex-col gap-2.5 rounded-xl border border-[#e4e7ec] bg-white p-5" aria-label="Who paid" data-test="order-paid">
                <h2 class="text-[15px] font-semibold tracking-tight">Who paid</h2>
                <div class="flex justify-between text-[13px]"><span class="text-[#475467]">Paid by your employer</span><span>{{ $summary['employer_total'] }}</span></div>
                <div class="flex justify-between text-[13px]"><span class="text-[#475467]">Paid by card</span><span>{{ $summary['card_total'] }}</span></div>
                <div class="flex justify-between text-[13px]"><span class="text-[#475467]">GST included</span><span>{{ $summary['gst_total'] }}</span></div>
            </section>

            @if ($address !== null || $fields !== [])
                <section class="flex flex-col gap-2 rounded-xl border border-[#e4e7ec] bg-white p-5" aria-label="Delivery" data-test="order-delivery">
                    <h2 class="text-[15px] font-semibold tracking-tight">Delivery</h2>
                    @if ($address !== null)
                        <p class="text-xs font-medium text-[#667085]">Sent to</p>
                        <p class="text-[13px]">{{ $place }}<br>{{ $address }}</p>
                    @endif
                    @foreach ($fields as $field)
                        <p class="text-xs font-medium text-[#667085]">{{ $field['label'] }}</p><p class="text-[13px]">{{ $field['value'] }}</p>
                    @endforeach
                </section>
            @endif
        </aside>
    </div>
</div>
