{{-- My orders heading and filters, Figma 33:582. Every value is plain text; Blade escapes it. --}}
<div class="pt" data-test="my-orders-head">
    <div class="pt-row" style="gap:24px">
        <div class="pt-shop-head__title"><h1 class="pt-h1">My orders</h1><p class="pt-sub">Orders you placed, and orders placed for you.</p></div>
        <a class="pt-btn" href="{{ $shopUrl }}"><span class="pt-i pt-i--cart-add" aria-hidden="true"></span>Shop again</a>
    </div>
    <div class="pt-pills" role="group" aria-label="Show">
        @foreach (['all' => 'All', 'open' => 'Open', 'delivered' => 'Delivered', 'returns' => 'Returns'] as $key => $label)
            <button type="button" class="pt-pill" wire:click="showOnly('{{ $key }}')" aria-pressed="{{ $tab === $key ? 'true' : 'false' }}">{{ $label }} · {{ $counts[$key] }}</button>
        @endforeach
    </div>
</div>
