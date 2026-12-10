{{-- The cart. Every value is plain text; Blade escapes it. --}}
<div class="sf">
    @if ($lines === [] && $stale === [])
        <div class="sf-card sf-done">
            <div class="sf-done__tick" aria-hidden="true">🛒</div>
            <h2 class="sf-h2">Your cart is empty</h2>
            <p class="sf-muted">Find your uniform in the shop and add it here.</p>
            <a class="sf-btn" href="{{ $shopUrl }}">Go to the shop</a>
        </div>
    @else
        @foreach ($stale as $item)
            <div class="sf-banner sf-banner--bad" role="alert" wire:key="stale{{ $item['id'] }}" style="display:flex;justify-content:space-between;gap:1rem;align-items:center">
                <span><strong>{{ $item['name'] }}</strong>: {{ $item['reason'] }}</span>
                <button type="button" class="sf-btn sf-btn--link" wire:click="remove({{ $item['id'] }})">Remove</button>
            </div>
        @endforeach

        @if ($problem !== null)
            <div class="sf-banner sf-banner--pay" role="alert">{{ $problem }}</div>
        @endif

        <div class="sf-checkout">
            <section class="sf-card" aria-label="Items in your cart">
                <h2 class="sf-h2" style="margin-bottom:.5rem">Items</h2>
                <div class="sf-lines">
                    @foreach ($lines as $line)
                        <div class="sf-line" wire:key="line{{ $line['id'] }}">
                            <div>
                                <div class="sf-line__name">{{ $line['name'] }}</div>
                                <div class="sf-muted">{{ $line['unit'] }} each, incl. GST</div>
                            </div>
                            <div style="display:grid;gap:.25rem;justify-items:end">
                                <div class="sf-stepper">
                                    <button type="button" wire:click="setQuantity({{ $line['id'] }}, {{ max(1, $line['quantity'] - 1) }})" aria-label="One fewer" @disabled($line['quantity'] <= 1)>−</button>
                                    <span aria-live="polite">{{ $line['quantity'] }}</span>
                                    <button type="button" wire:click="setQuantity({{ $line['id'] }}, {{ $line['quantity'] + 1 }})" aria-label="One more">+</button>
                                </div>
                                <button type="button" class="sf-btn sf-btn--link" wire:click="remove({{ $line['id'] }})">Remove</button>
                            </div>
                            <div class="sf-line__total">{{ $line['total'] }}</div>
                        </div>
                    @endforeach
                </div>
            </section>

            <aside class="sf-sticky" style="display:grid;gap:1rem">
                @if ($totals !== null)
                    <section class="sf-card" aria-label="Who pays">
                        <h2 class="sf-h2" style="margin-bottom:.75rem">Who pays</h2>
                        <div style="display:grid;gap:.9rem">
                            @if ($covered !== [])
                                <div>
                                    <span class="sf-badge sf-badge--ok">Covered by allowance</span>
                                    @foreach ($covered as $row)
                                        <div class="sf-muted" style="margin-top:.25rem">{{ $row['quantity'] }} × {{ $row['name'] }}</div>
                                    @endforeach
                                </div>
                            @endif
                            @if ($paid !== [])
                                <div>
                                    <span class="sf-badge sf-badge--pay">You pay</span>
                                    @foreach ($paid as $row)
                                        <div class="sf-muted" style="margin-top:.25rem">{{ $row['quantity'] }} × {{ $row['name'] }}: {{ $row['total'] }}</div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                        <div class="sf-totals" style="margin-top:1rem">
                            <div><span>Covered by allowance</span><span>{{ $totals['employer'] }}</span></div>
                            <div><span>You pay by card</span><span>{{ $totals['card'] }}</span></div>
                            <div class="sf-muted"><span>GST included</span><span>{{ $totals['gst'] }}</span></div>
                            <div class="sf-totals__big"><span>Order total</span><span>{{ $totals['all'] }}</span></div>
                        </div>
                        <p class="sf-muted" style="margin:.75rem 0 0">This is for an order for yourself. Ordering for someone else is on the next page.</p>
                    </section>
                @endif

                @if ($canCheckout)
                    <a class="sf-btn sf-btn--big" href="{{ $checkoutUrl }}">Continue to checkout</a>
                @else
                    <button type="button" class="sf-btn sf-btn--big" disabled>Continue to checkout</button>
                @endif
                <a class="sf-btn sf-btn--ghost sf-btn--big" href="{{ $shopUrl }}">Keep shopping</a>
            </aside>
        </div>
    @endif
</div>
