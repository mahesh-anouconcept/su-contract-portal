{{-- One product, Figma 33:211. Every value is plain text; Blade escapes it. --}}
@php
    $money = fn (int $cents): string => \App\Orders\OrderSummary::dollars($cents);
    $colours = collect($product['variants'])->pluck('colour')->filter()->unique()->values();
    $shown = collect($product['variants'])->when($colours->isNotEmpty() && $this->colour !== null, fn ($variants) => $variants->where('colour', $this->colour))->values();
    $unit = $display['cents'] ?? 0;
    $coveredCents = $cover !== null && $cover['ok'] ? $unit * $cover['covered'] : 0;
    $employerUnits = $cover !== null && $cover['ok'] ? max(0, $this->quantity - $cover['covered'] - $cover['paid']) : 0;
@endphp
<div class="pt sf" data-test="product">
    <nav class="pt-crumbs" aria-label="Breadcrumb">
        <a href="{{ $shopUrl }}">Shop</a>
        @if ($product['category'] !== null)<span>/</span><a href="{{ $shopUrl }}?category={{ $product['category']['id'] }}">{{ $product['category']['name'] }}</a>@endif
        <span>/</span><span class="is-current">{{ $product['name'] }}</span>
    </nav>

    <div class="pt-detail">
        <div class="pt-gallery">
            <div class="pt-gallery__main">
                @if ($this->imageId !== null)
                    <img src="{{ route('filament.portal.shop-media', ['productId' => $product['id'], 'mediaId' => $this->imageId, 'size' => 'medium']) }}" alt="{{ $product['name'] }}">
                @else
                    <span class="pt-i pt-i--image" style="width:56px;height:56px" aria-hidden="true"></span>
                @endif
            </div>
            @if (count($product['images']) > 1)
                <div class="pt-gallery__thumbs">
                    @foreach ($product['images'] as $image)
                        <button type="button" class="pt-thumb" wire:click="chooseImage({{ $image }})" aria-pressed="{{ $this->imageId === $image ? 'true' : 'false' }}" aria-label="Show photo {{ $loop->iteration }}">
                            <img src="{{ route('filament.portal.shop-media', ['productId' => $product['id'], 'mediaId' => $image, 'size' => 'small']) }}" alt="">
                        </button>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="pt-buy">
            @if ($product['category'] !== null)<span class="pt-badge pt-badge--neutral" style="align-self:flex-start">{{ $product['category']['name'] }}</span>@endif
            <h1 class="pt-display">{{ $product['name'] }}</h1>

            @if ($display !== null)
                <div class="pt-priceline">
                    <span class="pt-price">@if ($chosen === null && $prices > 1)<span class="pt-sub">From </span>@endif{{ $money($display['cents']) }}</span>
                    <span class="pt-sub" style="color:var(--text-tertiary)">inc. GST</span>
                    @if ($cover !== null && $cover['ok'] && $cover['covered'] > 0)
                        <span class="pt-badge"><span class="pt-i pt-i--check" aria-hidden="true"></span>Paid from your allowance</span>
                    @elseif ($cover !== null && $cover['ok'] && $cover['paid'] === 0)
                        <span class="pt-badge pt-badge--info">Paid by your employer</span>
                    @endif
                </div>
            @endif

            @if ($product['description'] !== '')
                <p class="pt-body">{{ $product['description'] }}</p>
            @endif

            @if ($product['variants'] === [])
                <div class="sf-banner sf-banner--bad" role="status">This item has no price for your contract yet, so it can’t be ordered.</div>
            @else
                @if ($colours->isNotEmpty())
                    <p class="pt-label">Colour · {{ $this->colour }}</p>
                    <div class="pt-swatches" role="group" aria-label="Colour">
                        @foreach ($colours as $colour)
                            <button type="button" class="pt-swatch" wire:click="chooseColour(@js($colour))" aria-pressed="{{ $this->colour === $colour ? 'true' : 'false' }}" aria-label="{{ $colour }}" title="{{ $colour }}"><span style="background: {{ \App\Filament\Client\Shell\Swatch::hex($colour) }}"></span></button>
                        @endforeach
                    </div>
                @endif

                <div class="pt-row"><span class="pt-label" id="size-label">{{ $shown->contains(fn ($v) => $v['size'] !== null) ? 'Size' : 'Size and colour' }}</span></div>
                <div class="pt-sizes" role="group" aria-labelledby="size-label">
                    @foreach ($shown as $variant)
                        @php($out = ! $variant['can_add'])
                        <button type="button" class="pt-size {{ $out ? 'is-out' : '' }}" wire:click="chooseVariant({{ $variant['id'] }})" aria-pressed="{{ $this->variantId === $variant['id'] ? 'true' : 'false' }}" title="{{ $variant['stock'] }}" @disabled($out)>
                            <span class="pt-size__name">{{ $variant['size'] ?? ($variant['option'] !== '' ? $variant['option'] : $variant['sku']) }}</span>
                            @if ($out)<span class="pt-size__note">Out</span>@elseif ($variant['can_add'] && $variant['left'] > 0 && $variant['left'] <= 5)<span class="pt-size__note is-low">{{ $variant['left'] }} left</span>@endif
                        </button>
                    @endforeach
                </div>

                @if ($last !== null)
                    <p class="pt-body" data-test="last-ordered">Not sure? {{ $firstName }}, you ordered {{ $last['label'] }} in your last {{ \Illuminate\Support\Str::lower(\Illuminate\Support\Str::before($product['name'], ' · ')) }} ({{ $last['date'] }}).</p>
                @endif

                <div class="pt-add">
                    <div class="pt-qty">
                        <button type="button" wire:click="step(-1)" aria-label="One fewer">−</button>
                        <span aria-live="polite">{{ $this->quantity }}</span>
                        <button type="button" wire:click="step(1)" aria-label="One more">+</button>
                    </div>
                    <button type="button" class="pt-btn" style="flex:1; height:44px" wire:click="addToCart" wire:loading.attr="disabled" @disabled($chosen === null || ! $chosen['can_add'] || ($cover !== null && ! $cover['ok']))><span class="pt-i pt-i--cart-add" aria-hidden="true"></span>{{ $chosen === null ? 'Choose a size' : 'Add to cart' }}</button>
                </div>

                @if ($cover !== null)
                    <section class="pt-who" aria-label="Who pays for this item">
                        <p class="pt-label">Who pays for this item</p>
                        @if (! $cover['ok'])
                            <p class="pt-who__note" role="status">{{ $cover['message'] }}</p>
                        @else
                            @if ($coveredCents > 0)<div class="pt-who__row"><span>Your allowance</span><span>{{ $money($coveredCents) }}</span></div>@endif
                            @if ($employerUnits > 0)<div class="pt-who__row"><span>Employer pays</span><span>{{ $money($unit * $employerUnits) }}</span></div>@endif
                            @if ($coveredCents > 0 || $cover['pay_cents'] > 0)<div class="pt-who__row"><span>You pay</span><span class="is-strong">{{ $money($cover['pay_cents']) }}</span></div>@endif
                            @if ($meter !== null && $cover['covered'] > 0)<p class="pt-who__note">{{ max(0, $meter['left'] - $cover['covered']) }} left in your allowance after this.</p>@endif
                            <span class="pt-sr" role="status">{{ $cover['message'] }}</span>
                        @endif
                    </section>
                @endif

                @if ($policy['decoration'] !== null)
                    <p class="pt-note-line" data-test="lead-time"><span class="pt-i pt-i--truck" aria-hidden="true"></span>{{ $policy['decoration']['method'] }} to order{{ $policy['decoration']['lead_days'] > 0 ? ' · adds '.$policy['decoration']['lead_days'].' business '.\Illuminate\Support\Str::plural('day', $policy['decoration']['lead_days']).' to delivery' : '' }}{{ $branch !== null ? ' · ships to '.$branch : '' }}</p>
                @endif

                @if ($policy['return_days'] !== null)
                    <div class="pt-acc" data-test="returns-info">
                        <details>
                            <summary><span>{{ $policy['return_days'] > 0 ? 'Returns: '.$policy['return_days'].' days after delivery' : 'Returns: not accepted for a change of mind' }}</span><span class="pt-acc__plus" aria-hidden="true"></span></summary>
                            <div class="pt-acc__body">
                                @if ($policy['reasons'] !== [])<p>Reasons you can give: {{ implode(', ', $policy['reasons']) }}.</p>@endif
                                @if ($policy['decoration'] !== null && $policy['decoration']['no_change'])<p>{{ $policy['decoration']['method'] }} items can’t be returned for a change of mind. Faulty items can always be returned.</p>@endif
                            </div>
                        </details>
                    </div>
                @endif
            @endif
        </div>
    </div>
</div>
