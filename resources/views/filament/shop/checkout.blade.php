{{-- Checkout. Every value is plain text; Blade escapes it. The server re-checks everything on "Place order". --}}
<div class="sf">
    @if ($preview === null)
        <div class="sf-banner sf-banner--pay" role="alert">
            {{ $problem }}
            <div style="margin-top:.5rem"><a class="sf-btn sf-btn--ghost" href="{{ $cartUrl }}">Back to my cart</a></div>
        </div>
    @endif

    <div class="sf-checkout">
        <div class="sf-steps">
            @if (count($people) > 1)
                <section class="sf-card sf-step" aria-labelledby="step-who">
                    <div class="sf-step__head"><span class="sf-step__num">1</span><h2 class="sf-h2" id="step-who">Who is this order for?</h2></div>
                    <select class="sf-select" wire:model.live="wearerId" aria-labelledby="step-who">
                        @foreach ($people as $person)
                            <option value="{{ $person['id'] }}">{{ $person['name'] }}</option>
                        @endforeach
                    </select>
                    <p class="sf-muted" style="margin:0">Their allowance is used, and the order is sent to an address your contract allows for them.</p>
                </section>
            @endif

            <section class="sf-card sf-step" aria-labelledby="step-delivery">
                <div class="sf-step__head"><span class="sf-step__num">{{ count($people) > 1 ? 2 : 1 }}</span><h2 class="sf-h2" id="step-delivery">Delivery</h2></div>
                @if ($preview !== null)
                    @foreach ($preview->choices as $choice)
                        @if ($choice->needsAddress)
                            <div class="sf-banner sf-banner--pay" role="status">
                                <strong>{{ $choice->name }} has no delivery address yet.</strong>
                                Add one to continue.
                                <div style="margin-top:.6rem"><button type="button" class="sf-btn" wire:click="mountAction('addAddress')">Add a delivery address</button></div>
                            </div>
                        @else
                            <label class="sf-choice" wire:key="choice-{{ $choice->key }}">
                                <input type="radio" wire:model.live="delivery" value="{{ $choice->key }}" name="delivery">
                                <span>
                                    <strong>{{ $choice->name }}</strong>
                                    <span class="sf-badge sf-badge--ok" style="margin-left:.4rem">{{ str_replace('_', ' ', $choice->destination->value) }}</span><br>
                                    <span class="sf-muted">{{ $choice->address['recipient'] !== '' ? $choice->address['recipient'].', ' : '' }}{{ $choice->address['line_one'] }}{{ $choice->address['line_two'] ? ', '.$choice->address['line_two'] : '' }}, {{ $choice->address['suburb'] }} {{ $choice->address['state'] }} {{ $choice->address['postcode'] }}</span>
                                </span>
                            </label>
                        @endif
                    @endforeach
                    @error('delivery')<div class="sf-error">{{ $message }}</div>@enderror
                @else
                    <p class="sf-muted" style="margin:0">Delivery choices show once your cart is ready.</p>
                @endif
            </section>

            @if ($preview !== null && $preview->fields !== [])
                <section class="sf-card sf-step" aria-labelledby="step-details">
                    <div class="sf-step__head"><span class="sf-step__num">{{ count($people) > 1 ? 3 : 2 }}</span><h2 class="sf-h2" id="step-details">Order details</h2></div>
                    <div class="sf-form">
                        @foreach ($preview->fields as $field)
                            <div class="{{ $field['type'] === 'yes_no' ? 'sf-wide' : '' }}" wire:key="field-{{ $field['key'] }}">
                                @if ($field['type'] === 'yes_no')
                                    <label style="display:flex;gap:.6rem;align-items:center"><input type="checkbox" wire:model="fields.{{ $field['key'] }}"> {{ $field['label'] }}{{ $field['required'] ? ' *' : '' }}</label>
                                @else
                                    <label class="sf-label" for="f-{{ $field['key'] }}">{{ $field['label'] }}{{ $field['required'] ? ' *' : '' }}</label>
                                    @if ($field['type'] === 'choice')
                                        <select id="f-{{ $field['key'] }}" class="sf-select" wire:model="fields.{{ $field['key'] }}">
                                            <option value="">Choose…</option>
                                            @foreach ($field['choices'] as $option)
                                                <option value="{{ $option }}">{{ $option }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <input id="f-{{ $field['key'] }}" class="sf-input" wire:model="fields.{{ $field['key'] }}"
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

        <aside class="sf-sticky" style="display:grid;gap:1rem">
            <section class="sf-card" aria-labelledby="step-review">
                <div class="sf-step__head" style="margin-bottom:.75rem"><h2 class="sf-h2" id="step-review">Review</h2></div>
                @if ($preview !== null)
                    <div class="sf-lines">
                        @foreach ($lines as $line)
                            <div class="sf-line" style="grid-template-columns:minmax(0,1fr) auto">
                                <div>
                                    <div class="sf-line__name">{{ $line['quantity'] }} × {{ $line['name'] }}</div>
                                    <span class="sf-badge {{ $line['covered'] ? 'sf-badge--ok' : 'sf-badge--pay' }}">{{ $line['covered'] ? 'Covered by allowance' : 'You pay' }}</span>
                                </div>
                                <div class="sf-line__total">{{ $line['covered'] ? '–' : $line['total'] }}</div>
                            </div>
                        @endforeach
                    </div>
                    <div class="sf-totals" style="margin-top:.75rem">
                        <div><span>Covered by allowance</span><span>{{ $totals['employer'] }}</span></div>
                        <div><span>You pay by card</span><span>{{ $totals['card'] }}</span></div>
                        <div class="sf-muted"><span>GST included</span><span>{{ $totals['gst'] }}</span></div>
                        <div class="sf-totals__big"><span>Order total</span><span>{{ $totals['all'] }}</span></div>
                    </div>
                    @if ($preview->approvalNote !== null)
                        <div class="sf-banner sf-banner--info" style="margin-top:1rem">{{ $preview->approvalNote }}</div>
                    @endif
                    @if ($preview->totals['card_cents'] > 0)
                        <p class="sf-muted" style="margin:.75rem 0 0">After you place the order, you pay {{ $totals['card'] }} by card.</p>
                    @endif
                @else
                    <p class="sf-muted" style="margin:0">Nothing to review yet.</p>
                @endif
            </section>

            <button type="button" class="sf-btn sf-btn--big" wire:click="placeOrder" wire:loading.attr="disabled" wire:target="placeOrder"
                    @disabled($preview === null || $this->delivery === '')>
                <span wire:loading.remove wire:target="placeOrder">Place order</span>
                <span wire:loading wire:target="placeOrder">Placing your order…</span>
            </button>
            <a class="sf-btn sf-btn--ghost sf-btn--big" href="{{ $cartUrl }}">Back to my cart</a>
        </aside>
    </div>
</div>
