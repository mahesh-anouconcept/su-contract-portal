{{-- Order confirmation and order page, Figma 30:588. Every value is plain text; Blade escapes it. --}}
@php
    $waitingForPayment = $state === \App\Enums\OrderState::AwaitingPayment;
    $stateTone = ['awaiting_payment' => 'bg-[#fff7e6] text-[#a15c07]', 'awaiting_approval' => 'bg-[#fff7e6] text-[#a15c07]', 'cancelled' => 'bg-[#fdecec] text-[#b42323]', 'rejected' => 'bg-[#fdecec] text-[#b42323]'][$state->value] ?? ($state === \App\Enums\OrderState::Delivered ? 'bg-[#ecf8ef] text-[#1f7a42]' : 'bg-[#eef0f3] text-[#344054]');
@endphp
<div class="pt sf" data-test="client-order">
    <a href="{{ $ordersUrl }}" class="pt-back" data-test="order-back"><span class="pt-i pt-i--arrow-left" aria-hidden="true"></span>My orders</a>

    <div class="pt-row" style="gap:12px">
        <div class="pt-shop-head__title">
            <div class="pt-row" style="gap:10px">
                <h1 class="pt-h1">Order #{{ $summary['order_id'] }}</h1>
                <span class="pt-badge {{ $state === \App\Enums\OrderState::Delivered ? 'pt-badge--success' : (in_array($state->value, ['awaiting_payment', 'awaiting_approval'], true) ? 'pt-badge--warning' : (in_array($state->value, ['cancelled', 'rejected'], true) ? 'pt-badge--danger' : 'pt-badge--neutral')) }}" data-test="order-state">@if ($state === \App\Enums\OrderState::Delivered)<span class="pt-i pt-i--check" aria-hidden="true"></span>@endif{{ $summary['state'] }}</span>
                @if ($progress['returned_units'] > 0)<span class="pt-badge pt-badge--neutral" data-test="order-returned"><span class="pt-i pt-i--return" aria-hidden="true"></span>{{ $progress['returned_units'] }} {{ \Illuminate\Support\Str::plural('item', $progress['returned_units']) }} returned</span>@endif
            </div>
            <p class="pt-sub">Placed {{ $progress['delivered_on'] !== null ? \Illuminate\Support\Str::before($placed, ' at') : $placed }}@if ($progress['delivered_on'] !== null) · delivered{{ $place !== null ? ' to '.$place : '' }} on {{ $progress['delivered_on'] }}@endif @if ($summary['buyer'] !== $summary['wearer']) · for {{ $summary['wearer'] }}, placed by {{ $summary['buyer'] }}@endif</p>
        </div>
        @if ($canReturn)
            <a class="pt-btn pt-btn--secondary" href="{{ $returnsUrl }}"><span class="pt-i pt-i--return" aria-hidden="true"></span>Start a return</a>
        @endif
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
            <section class="pt-card" aria-label="Items" data-test="order-items">
                <h2 class="pt-h3 pt-card__title">Items · {{ count($summary['lines']) }}</h2>
                @foreach ($summary['lines'] as $line)
                    @php
                        $split = preg_match('/^(.*?) \((.*)\)$/', $line['label'], $m) === 1 ? [$m[1], $m[2]] : [$line['label'], null];
                        $back = $progress['line_notes'][$line['id']] ?? null;
                    @endphp
                    <div class="pt-cartline" data-test="order-line">
                        <span class="pt-cartline__img" style="width:48px;height:48px"><span class="pt-i pt-i--package" aria-hidden="true"></span></span>
                        <div class="pt-cartline__text" style="gap:2px">
                            <span class="pt-cartline__name">{{ $split[0] }}</span>
                            <span class="pt-cartline__meta">{{ $split[1] ?? ($line['allowance'] ?? ($line['payer'] === 'Employer' ? 'Paid by your employer' : 'Paid by card')) }}@if ($back !== null) · returned {{ $back['on'] }}@if ($back['cents'] > 0), refunded {{ \App\Orders\OrderSummary::dollars($back['cents']) }}@endif @endif</span>
                        </div>
                        <span class="pt-sub">Qty {{ $line['quantity'] }}</span>
                        <span class="pt-cartline__total" @if ($back !== null && $back['units'] >= $line['quantity']) style="text-decoration:line-through" @endif>{{ $line['total'] }}</span>
                    </div>
                @endforeach
            </section>

            @include('filament.comments.thread', $comments)
        </div>

        <aside class="flex flex-col gap-5">
            <section class="pt-card pt-panel" aria-label="Progress" data-test="order-progress">
                <h2 class="pt-h3">Progress</h2>
                @forelse ($progress['steps'] as $step)
                    <div class="pt-step">
                        <span class="pt-i pt-i--check-circle" aria-hidden="true"></span>
                        <div><p class="pt-step__title">{{ $step['title'] }}</p><p class="pt-step__when">{{ $step['detail'] !== null && $step['detail'] !== '' ? $step['detail'] : $step['when'] }}@if ($step['detail'] !== null && $step['detail'] !== '' && ! str_starts_with($step['detail'], substr($step['when'], 0, 10))) <br>{{ $step['when'] }}@endif</p></div>
                    </div>
                @empty
                    <p class="pt-sub">Nothing has happened to this order yet.</p>
                @endforelse
            </section>

            <section class="pt-card pt-panel" style="gap:10px" aria-label="Who paid" data-test="order-paid">
                <h2 class="pt-h3">Who paid</h2>
                @php
                    $money = fn (int $cents): string => \App\Orders\OrderSummary::dollars($cents);
                    $viaAllowance = collect($summary['lines'])->where('payer', 'Employer')->whereNotNull('allowance')->sum('cents');
                    $employerOnly = collect($summary['lines'])->where('payer', 'Employer')->whereNull('allowance')->sum('cents');
                    $cardPaid = max(0, $summary['card_cents'] - $progress['refunded_cents']);
                @endphp
                @if ($viaAllowance > 0)<div class="pt-who__row"><span>Your allowance</span><span>{{ $money($viaAllowance) }}</span></div>@endif
                @if ($employerOnly > 0)<div class="pt-who__row"><span>{{ $brandName }} pays</span><span>{{ $money($employerOnly) }}</span></div>@endif
                <div class="pt-who__row"><span>Your card</span><span>{{ $summary['card_total'] }}</span></div>
                @if ($progress['refunded_cents'] > 0)<div class="pt-who__row"><span>Refunded to your card</span><span style="color:var(--status-danger-fg)">−{{ $money($progress['refunded_cents']) }}</span></div>@endif
                <div class="pt-who__row"><span>GST included</span><span>{{ $summary['gst_total'] }}</span></div>
                <div class="pt-rule"></div>
                <div class="pt-sumrow is-total"><span>You paid</span><span>{{ $money($cardPaid) }}</span></div>
                @if ($meter !== null)
                    <div class="pt-meter pt-meter--small">
                        <div class="pt-meter__row"><span>{{ $meter['label'] }}</span><span class="pt-spacer"></span><span>{{ $meter['left'] }} left of {{ $meter['total'] }}</span></div>
                        <div class="pt-meter__bar"><div class="pt-meter__fill" style="width: {{ $meter['percent'] }}%"></div></div>
                        <span class="pt-meter__note">Resets on {{ $meter['resets'] }}</span>
                    </div>
                @endif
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
