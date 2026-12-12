{{-- Order confirmation. Every value is plain text; Blade escapes it. --}}
@php($waitingForPayment = $state === \App\Enums\OrderState::AwaitingPayment)
<div class="sf">
    <section class="sf-card sf-done" aria-live="polite">
        <div class="sf-done__tick" aria-hidden="true">✓</div>
        <h2 style="font-size:1.5rem;font-weight:700;margin:0">Thank you, your order is in</h2>
        <p style="margin:0">Order number <strong>#{{ $summary['order_id'] }}</strong></p>
        <span class="sf-badge {{ $waitingForPayment ? 'sf-badge--pay' : 'sf-badge--ok' }}">{{ $summary['state'] }}</span>
    </section>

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

    <div class="sf-split">
        <section class="sf-card" aria-label="What you ordered">
            <h2 class="sf-h2" style="margin-bottom:.5rem">What you ordered</h2>
            <div class="sf-lines">
                @foreach ($summary['lines'] as $line)
                    <div class="sf-line" style="grid-template-columns:minmax(0,1fr) auto">
                        <div>
                            <div class="sf-line__name">{{ $line['quantity'] }} × {{ $line['label'] }}</div>
                            <span class="sf-badge {{ $line['payer'] === 'Employer' ? 'sf-badge--ok' : 'sf-badge--pay' }}">{{ $line['allowance'] ?? ($line['payer'] === 'Employer' ? 'Paid by your employer' : 'Paid by card') }}</span>
                        </div>
                        <div class="sf-line__total">{{ $line['total'] }}</div>
                    </div>
                @endforeach
            </div>
            <div class="sf-totals" style="margin-top:.75rem">
                <div><span>Paid by your employer</span><span>{{ $summary['employer_total'] }}</span></div>
                <div><span>Paid by card</span><span>{{ $summary['card_total'] }}</span></div>
                <div class="sf-muted"><span>GST included</span><span>{{ $summary['gst_total'] }}</span></div>
            </div>
        </section>

        <section class="sf-card" style="display:grid;gap:1rem;align-content:start">
            <div>
                <h2 class="sf-h2">For</h2>
                <p style="margin:.25rem 0 0">{{ $summary['wearer'] }}@if ($summary['buyer'] !== $summary['wearer']) <span class="sf-muted">(placed by {{ $summary['buyer'] }})</span>@endif</p>
            </div>
            @if ($address !== null)
                <div>
                    <h2 class="sf-h2">Sent to</h2>
                    <p style="margin:.25rem 0 0">{{ $place }}<br><span class="sf-muted">{{ $address }}</span></p>
                </div>
            @endif
            @foreach ($fields as $field)
                <div><h2 class="sf-h2">{{ $field['label'] }}</h2><p style="margin:.25rem 0 0">{{ $field['value'] }}</p></div>
            @endforeach
        </section>
    </div>

    <section class="sf-card" aria-label="What happens next">
        <h2 class="sf-h2" style="margin-bottom:.5rem">What happens next</h2>
        <ol class="sf-next">
            @if ($waitingForPayment)<li>Pay the card amount. Your order is held until you do.</li>@endif
            @if (in_array($state, [\App\Enums\OrderState::AwaitingPayment, \App\Enums\OrderState::AwaitingApproval], true))
                <li>Your order may need approval before it is sent. We’ll email you the result.</li>
            @endif
            <li>We pack your order and send it to the address above.</li>
            <li>You can follow its progress in the trail below.</li>
        </ol>
        @if ($summary['trail'] !== [])
            <div style="margin-top:1rem;display:grid;gap:.35rem">
                @foreach ($summary['trail'] as $event)
                    <div class="sf-muted">{{ $event['when'] }}: {{ $event['text'] }}</div>
                @endforeach
            </div>
        @endif
    </section>

    @include('filament.comments.thread', $comments)

    <div><a class="sf-btn sf-btn--ghost" href="{{ $shopUrl }}">Back to the shop</a></div>
</div>
