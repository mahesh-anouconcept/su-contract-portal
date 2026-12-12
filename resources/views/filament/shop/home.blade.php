{{-- The shop, Figma 33:2. Every value is plain text; Blade escapes it. --}}
<div class="pt sf" data-test="shop">
    @unless ($open)
        <div class="sf-banner sf-banner--info" role="status">
            <strong>Your contract hasn’t started yet.</strong> You can browse here once it is live. Contact us if you think this is wrong.
        </div>
    @else
        @if ($allowanceProblem !== null)
            <div class="sf-banner sf-banner--bad" role="alert">
                <strong>Your allowance can’t be shown right now.</strong> {{ $allowanceProblem }} Please contact Southern Uniforms.
            </div>
        @endif

        <div class="pt-shop-head">
            <div class="pt-shop-head__title">
                <h1 class="pt-h1">Shop</h1>
                <p class="pt-sub">@if ($place !== null)Uniform for {{ $place }}. @endif Prices include GST.</p>
            </div>
            @if ($meter !== null && $allowanceProblem === null)
                <section class="pt-meter" aria-label="Allowance" title="{{ $meter['groups'] }}" data-test="allowance-meter">
                    <div class="pt-meter__row"><span>{{ $meter['label'] }}</span><span class="pt-spacer"></span><span data-test="meter-left">{{ $meter['left'] }} left of {{ $meter['total'] }}</span></div>
                    <div class="pt-meter__bar" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $meter['total'] }}" aria-valuenow="{{ $meter['left'] }}"><div class="pt-meter__fill" style="width: {{ $meter['percent'] }}%"></div></div>
                    <span class="pt-meter__note">Resets on {{ $meter['resets'] }} · used {{ $meter['used'] }} this year</span>
                </section>
            @endif
        </div>

        <div class="pt-pills" role="group" aria-label="Categories">
            <button type="button" class="pt-pill" wire:click="chooseCategory(null)" aria-pressed="{{ $this->category === null ? 'true' : 'false' }}">All · {{ $total }}</button>
            @foreach ($categories as $category)
                <button type="button" class="pt-pill" wire:click="chooseCategory({{ $category['id'] }})" aria-pressed="{{ $this->category === $category['id'] ? 'true' : 'false' }}">{{ $category['name'] }} · {{ $category['count'] }}</button>
            @endforeach
            <span class="pt-spacer"></span>
            <div class="pt-sort"><label for="pt-sort">Sort</label><select id="pt-sort" wire:model.live="sort"><option value="popular">Most ordered</option><option value="newest">Newest first</option><option value="oldest">Oldest first</option></select><span class="pt-i pt-i--chevron-down" aria-hidden="true"></span></div>
        </div>

        @if ($products->isEmpty())
            <div class="sf-banner sf-banner--info" role="status">
                @if ($this->search !== '' || $this->category !== null)
                    Nothing matches. Try a different word, or clear the category.
                @else
                    There are no products in your contract yet.
                @endif
            </div>
        @else
            <div class="pt-grid">
                @foreach ($products as $product)
                    @php($cover = $covers[$product['id']] ?? null)
                    <a class="pt-product" href="{{ \App\Filament\Client\Pages\ProductPage::getUrl(['productId' => $product['id']]) }}" wire:key="p{{ $product['id'] }}">
                        <div class="pt-product__img">
                            @if ($product['image'] !== null)
                                <img src="{{ route('filament.portal.shop-media', ['productId' => $product['id'], 'mediaId' => $product['image'], 'size' => 'small']) }}" alt="{{ $product['name'] }}" loading="lazy">
                            @else
                                <span class="pt-i pt-i--image" aria-hidden="true"></span>
                            @endif
                        </div>
                        <div class="pt-product__body">
                            @if ($product['low_stock'])
                                <span class="pt-badge pt-badge--warning">Low stock</span>
                            @elseif ($cover !== null && $cover['ok'] && $cover['covered'] > 0)
                                <span class="pt-badge">Allowance</span>
                            @elseif ($cover !== null && $cover['ok'] && $cover['paid'] === 0)
                                <span class="pt-badge pt-badge--info">Employer pays</span>
                            @endif
                            <span class="pt-product__name">{{ $product['name'] }}</span>
                            <span class="pt-product__foot">
                                @if ($product['from_cents'] !== null)
                                    <span class="pt-product__price" title="From {{ \App\Orders\OrderSummary::dollars($product['from_cents']) }} incl. GST">{{ \App\Orders\OrderSummary::dollars($product['from_cents']) }}</span>
                                @endif
                                <span class="pt-spacer"></span>
                                @foreach ($product['colours'] as $colour)
                                    <span class="pt-dot" style="background: {{ \App\Filament\Client\Shell\Swatch::hex($colour) }}" title="{{ $colour }}"></span>
                                @endforeach
                            </span>
                        </div>
                    </a>
                @endforeach
            </div>

            @if ($products->lastPage() > 1)
                <nav class="pt-pager" aria-label="Pages">
                    <button type="button" class="pt-btn pt-btn--secondary" wire:click="goToPage({{ $products->currentPage() - 1 }})" @disabled($products->onFirstPage())>Previous</button>
                    <span class="pt-sub">Page {{ $products->currentPage() }} of {{ $products->lastPage() }}</span>
                    <button type="button" class="pt-btn pt-btn--secondary" wire:click="goToPage({{ $products->currentPage() + 1 }})" @disabled(! $products->hasMorePages())>Next</button>
                </nav>
            @endif
        @endif
    @endunless
</div>
