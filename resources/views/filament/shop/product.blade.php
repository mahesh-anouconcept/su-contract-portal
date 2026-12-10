{{-- One product. Every value is plain text; Blade escapes it. --}}
<div class="sf">
    <div class="sf-detail">
        <div class="sf-gallery">
            <div class="sf-gallery__main">
                @if ($this->imageId !== null)
                    <img src="{{ route('filament.portal.shop-media', ['productId' => $product['id'], 'mediaId' => $this->imageId, 'size' => 'medium']) }}" alt="{{ $product['name'] }}">
                @else
                    No photo yet
                @endif
            </div>
            @if (count($product['images']) > 1)
                <div class="sf-thumbs">
                    @foreach ($product['images'] as $image)
                        <button type="button" class="sf-thumb" wire:click="chooseImage({{ $image }})" aria-pressed="{{ $this->imageId === $image ? 'true' : 'false' }}" aria-label="Show photo {{ $loop->iteration }}">
                            <img src="{{ route('filament.portal.shop-media', ['productId' => $product['id'], 'mediaId' => $image, 'size' => 'small']) }}" alt="">
                        </button>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="sf-card" style="display:grid;gap:1.1rem;align-content:start">
            <div>
                <h2 style="font-size:1.5rem;font-weight:700;margin:0">{{ $product['name'] }}</h2>
                @if ($chosen !== null)
                    <div style="margin-top:.35rem">
                        <span class="sf-price" style="font-size:1.4rem">{{ \App\Orders\OrderSummary::dollars($chosen['cents']) }}</span>
                        <span class="sf-muted">each, incl. GST</span>
                    </div>
                @endif
            </div>

            @if ($product['description'] !== '')
                <p style="margin:0;line-height:1.55">{{ $product['description'] }}</p>
            @endif

            @if ($product['variants'] === [])
                <div class="sf-banner sf-banner--bad" role="status">This item has no price for your contract yet, so it can’t be ordered.</div>
            @else
                <div>
                    <span class="sf-label" id="size-label">Size and colour</span>
                    <div class="sf-sizes" role="group" aria-labelledby="size-label">
                        @foreach ($product['variants'] as $variant)
                            <button type="button" class="sf-size" wire:click="chooseVariant({{ $variant['id'] }})" aria-pressed="{{ $this->variantId === $variant['id'] ? 'true' : 'false' }}" @disabled(! $variant['can_add'])>{{ $variant['option'] !== '' ? $variant['option'] : $variant['sku'] }}</button>
                        @endforeach
                    </div>
                </div>

                @if ($chosen !== null)
                    <div class="sf-stock {{ $chosen['can_add'] ? 'sf-stock--in' : 'sf-stock--out' }}">{{ $chosen['stock'] }} <span class="sf-muted" style="font-weight:400">SKU {{ $chosen['sku'] }}</span></div>

                    <div>
                        <span class="sf-label">Quantity</span>
                        <div class="sf-stepper">
                            <button type="button" wire:click="step(-1)" aria-label="One fewer">−</button>
                            <span aria-live="polite">{{ $this->quantity }}</span>
                            <button type="button" wire:click="step(1)" aria-label="One more">+</button>
                        </div>
                    </div>

                    @if ($cover !== null)
                        <div class="sf-cover {{ ! $cover['ok'] ? 'sf-cover--bad' : ($cover['paid'] > 0 || $cover['pay_cents'] > 0 ? 'sf-cover--pay' : 'sf-cover--ok') }}" role="status">{{ $cover['message'] }}</div>
                    @endif

                    <button type="button" class="sf-btn sf-btn--big" wire:click="addToCart" wire:loading.attr="disabled" @disabled(! $chosen['can_add'] || ($cover !== null && ! $cover['ok']))>
                        Add to cart
                    </button>
                @else
                    <p class="sf-muted">Choose a size to see your price and allowance.</p>
                @endif
            @endif
        </div>
    </div>
</div>
