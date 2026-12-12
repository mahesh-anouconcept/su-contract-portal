{{-- The portal top bar, Figma 33:3. Brand slot, menu, search, cart and the signed-in person. Every value is escaped. --}}
<div class="pt-bar-ctn">
    <nav aria-label="Main" class="pt-bar" data-test="portal-topbar">
        <a href="{{ $shopUrl }}" class="pt-brand" data-test="brand-slot">
            @if ($logoUrl !== null)
                <img src="{{ $logoUrl }}" alt="" class="pt-brand__logo">
            @else
                <span class="pt-brand__tile">{{ \Illuminate\Support\Str::of($brand->name)->explode(' ')->filter()->map(fn ($w) => \Illuminate\Support\Str::upper(\Illuminate\Support\Str::substr($w, 0, 1)))->take(2)->implode('') }}</span>
            @endif
            <span class="pt-brand__text"><span class="pt-brand__name">{{ $brand->name }}</span><span class="pt-brand__sub">Uniform portal</span></span>
        </a>

        <ul class="pt-nav">
            @foreach ($navigation as $item)
                @php($active = $item->isActive() || ($shopFlow && $item->getLabel() === 'Shop'))
                <li><a href="{{ $item->getUrl() }}" @class(['pt-nav__item', 'is-active' => $active]) @if ($active) aria-current="page" @endif>{{ $item->getLabel() }}@if ($item->getBadge() !== null)<span class="pt-nav__badge">{{ $item->getBadge() }}</span>@endif</a></li>
            @endforeach
            @if ($more !== [])
                <li>
                    <x-filament::dropdown placement="bottom-start" teleport>
                        <x-slot name="trigger"><button type="button" class="pt-nav__item" aria-label="More pages">More</button></x-slot>
                        <x-filament::dropdown.list>
                            @foreach ($more as $item)
                                <x-filament::dropdown.list.item tag="a" :href="$item->getUrl()" :badge="$item->getBadge()">{{ $item->getLabel() }}</x-filament::dropdown.list.item>
                            @endforeach
                        </x-filament::dropdown.list>
                    </x-filament::dropdown>
                </li>
            @endif
        </ul>

        <form method="get" action="{{ $shopUrl }}" class="pt-search" role="search">
            <span class="pt-i pt-i--search" aria-hidden="true"></span>
            <input type="search" name="q" value="{{ request('q') }}" placeholder="Search products" aria-label="Search products" maxlength="60" autocomplete="off">
        </form>

        <a href="{{ $cartUrl }}" class="pt-cart" aria-label="My cart" data-test="cart-link">
            <span class="pt-i pt-i--bag" aria-hidden="true"></span>
            @if ($cartCount > 0)<span class="pt-cart__count" data-test="cart-count">{{ $cartCount }}</span>@endif
        </a>

        <x-filament::dropdown placement="bottom-end" teleport>
            <x-slot name="trigger">
                <button type="button" class="pt-user" aria-label="Open the account menu">
                    <span class="pt-avatar">{{ $initials }}</span>
                    <span class="pt-user__text"><span class="pt-user__name">{{ $name }}</span><span class="pt-user__role">{{ $role }}</span></span>
                </button>
            </x-slot>
            <x-filament::dropdown.list>
                @foreach ($this->getUserMenuItems() as $item)
                    {{ $item }}
                @endforeach
            </x-filament::dropdown.list>
        </x-filament::dropdown>
    </nav>
    <x-filament-actions::modals />
</div>
