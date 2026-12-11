{{-- The shop home. Every value is plain text; Blade escapes it. --}}
<div class="sf">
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

        @if ($allowance !== [])
            <section aria-label="My allowance">
                <div class="sf-allowance">
                    @foreach ($allowance as $row)
                        <div class="sf-allowance__item">
                            <div class="sf-allowance__num">{{ $row['left'] }}</div>
                            <div><strong>{{ $row['group'] }}</strong> left</div>
                            <div class="sf-muted">Resets {{ $row['until'] }}</div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        <div class="sf-toolbar">
            <input type="search" class="sf-search" wire:model.live.debounce.400ms="search" placeholder="Search by name or SKU" aria-label="Search products" maxlength="60">
            <div class="sf-chips" role="group" aria-label="Categories">
                @foreach ($categories as $category)
                    <button type="button" class="sf-chip" wire:click="chooseCategory({{ $category['id'] }})" aria-pressed="{{ $this->category === $category['id'] ? 'true' : 'false' }}">{{ $category['name'] }}</button>
                @endforeach
            </div>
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
            <div class="sf-grid">
                @foreach ($products as $product)
                    <a class="sf-product" href="{{ \App\Filament\Client\Pages\ProductPage::getUrl(['productId' => $product['id']]) }}" wire:key="p{{ $product['id'] }}">
                        <div class="sf-product__img">
                            @if ($product['image'] !== null)
                                <img src="{{ route('filament.portal.shop-media', ['productId' => $product['id'], 'mediaId' => $product['image'], 'size' => 'small']) }}" alt="{{ $product['name'] }}" loading="lazy">
                            @else
                                No photo yet
                            @endif
                        </div>
                        <div class="sf-product__body">
                            <span class="sf-product__name">{{ $product['name'] }}</span>
                            @if ($product['from_cents'] !== null)
                                <span class="sf-price">From {{ \App\Orders\OrderSummary::dollars($product['from_cents']) }} <span class="sf-muted">incl. GST</span></span>
                            @endif
                        </div>
                    </a>
                @endforeach
            </div>

            @if ($products->lastPage() > 1)
                <nav class="sf-pager" aria-label="Pages">
                    <button type="button" class="sf-btn sf-btn--ghost" wire:click="goToPage({{ $products->currentPage() - 1 }})" @disabled($products->onFirstPage())>Previous</button>
                    <span class="sf-muted">Page {{ $products->currentPage() }} of {{ $products->lastPage() }}</span>
                    <button type="button" class="sf-btn sf-btn--ghost" wire:click="goToPage({{ $products->currentPage() + 1 }})" @disabled(! $products->hasMorePages())>Next</button>
                </nav>
            @endif
        @endif
    @endunless
</div>
