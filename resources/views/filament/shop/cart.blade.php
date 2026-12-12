{{-- The cart, in the same look as the checkout of Figma 33:341. Every value is plain text; Blade escapes it. --}}
@php
    $parts = fn (string $label): array => preg_match('/^(.*?) \((.*)\)$/', $label, $m) === 1 ? [$m[1], $m[2]] : [$label, null];
    $count = collect($lines)->sum('quantity');
    $splitTotal = max(1, ($rawTotals['employer_cents'] ?? 0) + ($rawTotals['card_cents'] ?? 0));
@endphp
<div class="pt sf" data-test="cart">
    <h1 class="pt-h1">My cart</h1>

    @if ($lines === [] && $stale === [])
        <div class="pt-card pt-empty">
            <h2 class="pt-h3">Your cart is empty</h2>
            <p class="pt-sub">Find your uniform in the shop and add it here.</p>
            <a class="pt-btn" href="{{ $shopUrl }}">Go to the shop</a>
        </div>
    @else
        @foreach ($stale as $item)
            <div class="sf-banner sf-banner--bad" role="alert" wire:key="stale{{ $item['id'] }}" style="display:flex;justify-content:space-between;gap:1rem;align-items:center">
                <span><strong>{{ $item['name'] }}</strong>: {{ $item['reason'] }}</span>
                <button type="button" class="pt-btn pt-btn--secondary" wire:click="remove({{ $item['id'] }})">Remove</button>
            </div>
        @endforeach

        @if ($problem !== null)
            <div class="sf-banner sf-banner--pay" role="alert">{{ $problem }}</div>
        @endif

        <div class="pt-checkout">
            <div class="pt-checkout__main">
                <section class="pt-card" aria-label="Items in your cart">
                    <h2 class="pt-h3 pt-card__title">Your cart · {{ $count }} {{ $count === 1 ? 'item' : 'items' }}</h2>
                    @foreach ($lines as $line)
                        @php([$name, $option] = $parts($line['name']))
                        <div class="pt-cartline" wire:key="line{{ $line['id'] }}">
                            <span class="pt-cartline__img"><span class="pt-i pt-i--image" style="width:20px;height:20px" aria-hidden="true"></span></span>
                            <div class="pt-cartline__text">
                                <span class="pt-cartline__name">{{ $name }}</span>
                                <span class="pt-cartline__meta">{{ $option !== null ? $option.' · ' : '' }}{{ $line['unit'] }} each, incl. GST</span>
                            </div>
                            <div class="pt-qty pt-qty--small">
                                <button type="button" wire:click="setQuantity({{ $line['id'] }}, {{ max(1, $line['quantity'] - 1) }})" aria-label="One fewer" @disabled($line['quantity'] <= 1)>−</button>
                                <span aria-live="polite">{{ $line['quantity'] }}</span>
                                <button type="button" wire:click="setQuantity({{ $line['id'] }}, {{ $line['quantity'] + 1 }})" aria-label="One more">+</button>
                            </div>
                            <span class="pt-cartline__total">{{ $line['total'] }}</span>
                            <button type="button" class="pt-iconbtn" wire:click="remove({{ $line['id'] }})" aria-label="Remove {{ $name }} from your cart"><span class="pt-i pt-i--trash" aria-hidden="true"></span></button>
                        </div>
                    @endforeach
                </section>
            </div>

            <aside class="pt-checkout__side">
                @if ($totals !== null)
                    <section class="pt-card pt-panel" aria-label="Who pays">
                        <h2 class="pt-h3">Who pays</h2>
                        <div class="pt-splitbar" aria-hidden="true">
                            @if ($rawTotals['employer_cents'] > 0)<span style="flex: {{ $rawTotals['employer_cents'] }}; background: var(--brand-primary)"></span>@endif
                            @if ($rawTotals['card_cents'] > 0)<span style="flex: {{ $rawTotals['card_cents'] }}; background: var(--amber-500)"></span>@endif
                        </div>
                        @if ($covered !== [])
                            <div class="pt-payrow"><span class="pt-payrow__dot" style="background: var(--brand-primary)"></span><span class="pt-payrow__text"><span>Your allowance</span><span class="pt-payrow__sub">Covered by allowance</span>@foreach ($covered as $row)<span class="pt-payrow__sub">{{ $row['quantity'] }} × {{ $row['name'] }}</span>@endforeach</span><span class="pt-payrow__amt">{{ $totals['employer'] }}</span></div>
                        @endif
                        @if ($paid !== [])
                            <div class="pt-payrow"><span class="pt-payrow__dot" style="background: var(--amber-500)"></span><span class="pt-payrow__text"><span>You pay by card</span><span class="pt-payrow__sub">You pay</span>@foreach ($paid as $row)<span class="pt-payrow__sub">{{ $row['quantity'] }} × {{ $row['name'] }}: {{ $row['total'] }}</span>@endforeach</span><span class="pt-payrow__amt">{{ $totals['card'] }}</span></div>
                        @endif
                        <div class="pt-rule"></div>
                        <div class="pt-sumrow"><span>GST included</span><span>{{ $totals['gst'] }}</span></div>
                        <div class="pt-sumrow is-total"><span>Order total</span><span>{{ $totals['all'] }}</span></div>
                        <p class="pt-secure">This is for an order for yourself. Ordering for someone else is on the next page.</p>
                    </section>
                @endif

                @if ($canCheckout)
                    <a class="pt-btn pt-btn--block" href="{{ $checkoutUrl }}">Continue to checkout</a>
                @else
                    <button type="button" class="pt-btn pt-btn--block" disabled>Continue to checkout</button>
                @endif
                <a class="pt-btn pt-btn--secondary pt-btn--block" href="{{ $shopUrl }}">Keep shopping</a>
            </aside>
        </div>
    @endif
</div>
