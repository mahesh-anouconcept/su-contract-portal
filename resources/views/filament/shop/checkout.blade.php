{{-- Checkout, Figma 33:374. Every value is plain text; Blade escapes it. The server re-checks everything on "Place order". --}}
@php
    $money = fn (int $cents): string => \App\Orders\OrderSummary::dollars($cents);
    $countItems = collect($lines)->sum('quantity');
    $parts = fn (string $label): array => preg_match('/^(.*?) \((.*)\)$/', $label, $m) === 1 ? [$m[1], $m[2]] : [$label, null];
    $splitTotal = max(1, $split['allowance'] + $split['company'] + $split['card']);
@endphp
<div class="pt sf" data-test="checkout">
    <h1 class="pt-h1">Checkout</h1>

    @if ($preview === null)
        <div class="sf-banner sf-banner--pay" role="alert">
            {{ $problem }}
            <div style="margin-top:.5rem"><a class="pt-btn pt-btn--secondary" href="{{ $cartUrl }}">Back to my cart</a></div>
        </div>
    @endif

    <div class="pt-checkout">
        <div class="pt-checkout__main">
            @if (count($people) > 1)
                <section class="pt-card pt-panel" aria-labelledby="step-who">
                    <div class="pt-panel__head"><h2 class="pt-h3" id="step-who">Who is this order for?</h2><p class="pt-sub">Their allowance is used, and the order is sent to an address your contract allows for them.</p></div>
                    <select class="pt-field" wire:model.live="wearerId" aria-labelledby="step-who">
                        @foreach ($people as $person)
                            <option value="{{ $person['id'] }}">{{ $person['name'] }}</option>
                        @endforeach
                    </select>
                </section>
            @endif

            @if ($preview !== null)
                <section class="pt-card" aria-label="Your cart">
                    <h2 class="pt-h3 pt-card__title">Your cart · {{ $countItems }} {{ $countItems === 1 ? 'item' : 'items' }}</h2>
                    @foreach ($lines as $line)
                        @php([$name, $option] = $parts($line['name']))
                        <div class="pt-cartline" wire:key="line-{{ $loop->index }}">
                            <span class="pt-cartline__img"><span class="pt-i pt-i--image" style="width:20px;height:20px" aria-hidden="true"></span></span>
                            <div class="pt-cartline__text">
                                <span class="pt-cartline__name">{{ $name }}</span>
                                <span class="pt-cartline__meta">{{ $option !== null ? $option.' · ' : '' }}Qty {{ $line['quantity'] }}</span>
                                @if ($line['allowance'] > 0 && $line['card'] === 0 && $line['company'] === 0)
                                    <span class="pt-badge" title="Covered by allowance">Allowance</span>
                                @elseif ($line['allowance'] > 0)
                                    <span class="pt-badge" title="Covered by allowance">Allowance {{ $money($line['allowance']) }}@if ($line['card'] > 0) + you {{ $money($line['card']) }}@endif</span>
                                @elseif ($line['company'] > 0 && $line['card'] === 0)
                                    <span class="pt-badge pt-badge--info">{{ $brandName }} pays</span>
                                @else
                                    <span class="pt-badge pt-badge--warning">You pay</span>
                                @endif
                            </div>
                            <span class="pt-cartline__total">{{ $line['total'] }}</span>
                            @if ($line['cartLine'] !== null)
                                <button type="button" class="pt-iconbtn" wire:click="removeLine({{ $line['cartLine'] }})" aria-label="Remove {{ $name }} from your cart"><span class="pt-i pt-i--trash" aria-hidden="true"></span></button>
                            @endif
                        </div>
                    @endforeach
                </section>
            @endif

            <section class="pt-card pt-panel" aria-labelledby="step-delivery">
                <div class="pt-panel__head"><h2 class="pt-h3" id="step-delivery">Delivery</h2>@if ($preview !== null)<p class="pt-sub">{{ $deliversTo }}</p>@endif</div>
                @if ($preview !== null)
                    @foreach ($preview->choices as $choice)
                        @if ($choice->needsAddress)
                            <div class="sf-banner sf-banner--pay" role="status">
                                <strong>{{ $choice->name }} has no delivery address yet.</strong>
                                Add one to continue.
                                <div style="margin-top:.6rem"><button type="button" class="pt-btn" wire:click="mountAction('addAddress')">Add a delivery address</button></div>
                            </div>
                        @else
                            <label class="pt-choice {{ $this->delivery === $choice->key ? 'is-on' : '' }}" wire:key="choice-{{ $choice->key }}">
                                <input type="radio" wire:model.live="delivery" value="{{ $choice->key }}" name="delivery" class="pt-sr-input">
                                <span class="pt-radio" aria-hidden="true"></span>
                                <span class="pt-choice__text">
                                    <span class="pt-choice__name">{{ $choice->name }}</span>
                                    <span class="pt-choice__addr">{{ $choice->addressLabel() }}</span>
                                </span>
                            </label>
                        @endif
                    @endforeach
                    @unless ($homeOffered)
                        <div class="pt-choice is-off" aria-disabled="true">
                            <span class="pt-radio" aria-hidden="true"></span>
                            <span class="pt-choice__text"><span class="pt-choice__name">{{ \App\ContractEngine\Guided\SetupChoices::DELIVERY['person'] }}</span><span class="pt-choice__addr">Not offered in your contract</span></span>
                        </div>
                    @endunless
                    @error('delivery')<div class="sf-error">{{ $message }}</div>@enderror
                @else
                    <p class="pt-sub">Delivery choices show once your cart is ready.</p>
                @endif
            </section>

            @if ($preview !== null && $preview->fields !== [])
                <section class="pt-card pt-panel" aria-labelledby="step-details">
                    <div class="pt-panel__head"><h2 class="pt-h3" id="step-details">Order details</h2><p class="pt-sub">Asked for by {{ $brandName }}.</p></div>
                    <div class="pt-fields">
                        @foreach ($preview->fields as $field)
                            <div class="pt-fieldwrap {{ $field['type'] === 'yes_no' ? 'is-wide' : '' }}" wire:key="field-{{ $field['key'] }}">
                                @if ($field['type'] === 'yes_no')
                                    <label style="display:flex;gap:.6rem;align-items:center"><input type="checkbox" wire:model="fields.{{ $field['key'] }}"> {{ $field['label'] }}{{ $field['required'] ? ' *' : '' }}</label>
                                @else
                                    <label class="pt-label" for="f-{{ $field['key'] }}">{{ $field['label'] }} ({{ $field['required'] ? 'required' : 'optional' }})</label>
                                    @if ($field['type'] === 'choice')
                                        <select id="f-{{ $field['key'] }}" class="pt-field" wire:model="fields.{{ $field['key'] }}">
                                            <option value="">Choose…</option>
                                            @foreach ($field['choices'] as $option)
                                                <option value="{{ $option }}">{{ $option }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <input id="f-{{ $field['key'] }}" class="pt-field" wire:model="fields.{{ $field['key'] }}"
                                               type="{{ $field['type'] === 'date' ? 'date' : 'text' }}" @if ($field['type'] === 'number') inputmode="decimal" @endif maxlength="200">
                                    @endif
                                @endif
                                @error('fields.'.$field['key'])<div class="sf-error">{{ $message }}</div>@enderror
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>

        <aside class="pt-checkout__side">
            <section class="pt-card pt-panel" aria-labelledby="step-review">
                <h2 class="pt-h3" id="step-review">Who pays</h2>
                @if ($preview !== null)
                    <div class="pt-splitbar" aria-hidden="true">
                        @if ($split['allowance'] > 0)<span style="flex: {{ $split['allowance'] }}; background: var(--brand-primary)"></span>@endif
                        @if ($split['company'] > 0)<span style="flex: {{ $split['company'] }}; background: var(--status-info-dot)"></span>@endif
                        @if ($split['card'] > 0)<span style="flex: {{ $split['card'] }}; background: var(--amber-500)"></span>@endif
                    </div>
                    @if ($split['allowance'] > 0)
                        <div class="pt-payrow"><span class="pt-payrow__dot" style="background: var(--brand-primary)"></span><span class="pt-payrow__text"><span>Your allowance</span><span class="pt-payrow__sub">Covered by allowance</span></span><span class="pt-payrow__amt">{{ $money($split['allowance']) }}</span></div>
                    @endif
                    @if ($split['company'] > 0)
                        <div class="pt-payrow"><span class="pt-payrow__dot" style="background: var(--status-info-dot)"></span><span class="pt-payrow__text"><span>{{ $brandName }} pays</span><span class="pt-payrow__sub">Company-paid items</span></span><span class="pt-payrow__amt">{{ $money($split['company']) }}</span></div>
                    @endif
                    @if ($split['card'] > 0)
                        <div class="pt-payrow"><span class="pt-payrow__dot" style="background: var(--amber-500)"></span><span class="pt-payrow__text"><span>You pay by card</span><span class="pt-payrow__sub">{{ $split['allowance'] > 0 ? 'Over your allowance' : 'Not covered by an allowance' }}</span></span><span class="pt-payrow__amt">{{ $money($split['card']) }}</span></div>
                    @endif
                    <div class="pt-rule"></div>
                    <div class="pt-sumrow"><span>Subtotal</span><span>{{ $totals['all'] }}</span></div>
                    <div class="pt-sumrow"><span>Delivery</span><span>Free</span></div>
                    <div class="pt-sumrow"><span>GST included</span><span>{{ $totals['gst'] }}</span></div>
                    <div class="pt-sumrow is-total"><span>Total</span><span>{{ $totals['all'] }}</span></div>
                @else
                    <p class="pt-sub">Nothing to review yet.</p>
                @endif
            </section>

            @if ($preview !== null && $preview->approvalNote !== null)
                <div class="pt-callout pt-callout--warning" role="status">
                    <span class="pt-i pt-i--clock" aria-hidden="true"></span>
                    <div><p class="pt-callout__title">Needs approval</p><p>{{ $preview->approvalNote }}</p></div>
                </div>
            @endif

            @if ($preview !== null && $preview->totals['card_cents'] > 0)
                <section class="pt-card pt-panel" aria-label="Pay by card">
                    <h2 class="pt-h3">Pay {{ $totals['card'] }} by card</h2>
                    <p class="pt-sub">After you place the order, you pay {{ $totals['card'] }} by card.</p>
                    <p class="pt-secure"><span class="pt-i pt-i--lock" aria-hidden="true"></span>Secured by Stripe. We never see your full card number.</p>
                </section>
            @endif

            <button type="button" class="pt-btn pt-btn--block" wire:click="placeOrder" wire:loading.attr="disabled" wire:target="placeOrder"
                    @disabled($preview === null || $this->delivery === '')>
                <span wire:loading.remove wire:target="placeOrder">{{ $preview?->approvalNote !== null ? 'Send order for approval' : 'Place order' }}</span>
                <span wire:loading wire:target="placeOrder">Placing your order…</span>
            </button>
        </aside>
    </div>
</div>
