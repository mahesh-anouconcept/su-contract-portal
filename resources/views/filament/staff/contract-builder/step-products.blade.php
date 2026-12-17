{{-- Products and prices step: browse the catalogue and tick products, group them into the contract's own groups, quick-add a product. The price boxes are the form's own inputs below. --}}
@php
    $tip = fn (string $text) => 'x-tooltip="{ content: '.e(\Illuminate\Support\Js::from($text)).', theme: $store.theme }"';
    $field = 'style="border:1px solid #d0d5dd;border-radius:8px;padding:6px 10px;font-size:13px;background:#fff"';
@endphp
<div data-test="step-products" style="display:flex;flex-direction:column;gap:14px">
    @if (! $see)
        <p style="font-size:13px;color:#667085">You can’t see this contract’s catalogue.</p>
    @else
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
            <span data-test="products-count" style="flex:1;font-size:14px">{{ $count }} {{ $count === 1 ? 'variant' : 'variants' }} sold in this contract</span>
            @if ($canAdd)
                <x-filament::button color="gray" icon="heroicon-m-plus" wire:click="mountAction('addContractProducts')">Add products</x-filament::button>
                <x-filament::icon icon="heroicon-o-information-circle" class="size-5" style="color:#8e8ea9" x-tooltip="{ content: 'Picks products from the catalogue. Every variant is added; then set each price below.', theme: $store.theme }" />
            @endif
            @if ($canCreate)
                {{ $this->getAction('quickAddProduct') }}
            @endif
        </div>
        @if ($capped)<span style="font-size:12px;color:#667085">The first {{ $count }} variants are shown.</span>@endif

        @if ($canAdd)
            <div data-test="products-browse" style="border:1px solid #eef0f3;border-radius:10px;padding:12px;display:flex;flex-direction:column;gap:8px">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                    <strong style="font-size:13px">Catalogue</strong>
                    <input type="search" wire:model.live.debounce.300ms="productSearch" placeholder="Search by name or SKU" {!! $field !!} data-test="products-search">
                    <select wire:model="tickGroup" {!! $field !!} data-test="tick-group">
                        <option value="">No group</option>
                        @foreach ($groups as $group)<option value="{{ $group['id'] }}">{{ $group['name'] }}</option>@endforeach
                    </select>
                    <x-filament::button color="gray" size="sm" wire:click="addTicked" data-test="add-ticked">Add ticked products</x-filament::button>
                    <x-filament::icon icon="heroicon-o-information-circle" class="size-5" style="color:#8e8ea9" x-tooltip="{ content: 'Tick several products, choose one of this contract’s groups, then add them all at once. Every variant is added; set each price below.', theme: $store.theme }" />
                </div>
                <div style="max-height:220px;overflow:auto;display:flex;flex-direction:column;gap:4px">
                    @forelse ($catalogue as $row)
                        <label style="display:flex;align-items:center;gap:8px;font-size:13px">
                            <input type="checkbox" wire:model="ticked" value="{{ $row['id'] }}" @disabled($row['sold'])>
                            <span>{{ $row['name'] }}</span>
                            @if ($row['sold'])<span style="color:#667085">On this contract</span>@endif
                        </label>
                    @empty
                        <span style="font-size:13px;color:#667085">No products match.</span>
                    @endforelse
                </div>
            </div>
        @endif

        @if ($live && $canAdd)
            <div data-test="products-proof" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap">
                <input type="text" wire:model="proofReason" placeholder="Reason for the change" {!! $field !!} data-test="proof-reason">
                <input type="file" wire:model="proof" accept=".pdf,.png,.jpg,.jpeg" data-test="proof-file">
                <x-filament::icon icon="heroicon-o-information-circle" class="size-5" style="color:#8e8ea9" x-tooltip="{ content: 'This contract is live. A product or price change needs a written reason and proof (a PDF or an image). Both are attached to the change, audited and stored privately.', theme: $store.theme }" />
            </div>
            @error('proofReason')<span style="font-size:12px;color:#b42323">{{ $message }}</span>@enderror
        @endif

        <div data-test="products-groups" style="display:flex;flex-direction:column;gap:6px">
            <div style="display:flex;align-items:center;gap:6px"><strong style="font-size:13px">Product groups</strong>
                <x-filament::icon icon="heroicon-o-information-circle" class="size-5" style="color:#8e8ea9" x-tooltip="{ content: 'This contract’s own groups, for example Tops or Footwear. They belong to this contract only. A group that holds products can’t be removed.', theme: $store.theme }" />
            </div>
            @foreach ($groups as $group)
                <div style="display:flex;align-items:center;gap:6px" wire:key="group-{{ $group['id'] }}">
                    <input type="text" value="{{ $group['name'] }}" {!! $field !!} @disabled(! $canGroup) wire:change="renameGroup({{ $group['id'] }}, $event.target.value)">
                    <span style="font-size:12px;color:#667085">{{ $group['products'] }} {{ $group['products'] === 1 ? 'product' : 'products' }}</span>
                    @if ($canGroup)
                        <x-filament::icon-button icon="heroicon-m-arrow-up" size="sm" color="gray" wire:click="moveGroup({{ $group['id'] }}, -1)" label="Move up" />
                        <x-filament::icon-button icon="heroicon-m-arrow-down" size="sm" color="gray" wire:click="moveGroup({{ $group['id'] }}, 1)" label="Move down" />
                        @if ($group['products'] > 0)
                            <x-filament::icon-button icon="heroicon-m-trash" size="sm" color="gray" disabled label="Remove" />
                            <x-filament::icon icon="heroicon-o-information-circle" class="size-5" style="color:#8e8ea9" x-tooltip="{ content: 'This group holds {{ $group['products'] }} {{ $group['products'] === 1 ? 'product' : 'products' }}. Move them to another group first.', theme: $store.theme }" />
                        @else
                            <x-filament::icon-button icon="heroicon-m-trash" size="sm" color="danger" wire:click="removeGroup({{ $group['id'] }})" label="Remove" />
                        @endif
                    @endif
                </div>
            @endforeach
            @if ($canGroup)
                <div style="display:flex;align-items:center;gap:8px">
                    <input type="text" wire:model="newGroupName" wire:keydown.enter="addGroup" placeholder="New group name" {!! $field !!} data-test="new-group">
                    <x-filament::button color="gray" size="sm" wire:click="addGroup" data-test="add-group">Add group</x-filament::button>
                </div>
            @endif
        </div>

        @if ($sold !== [])
            <div data-test="products-sold" style="display:flex;flex-direction:column;gap:4px">
                @foreach ($sold as $row)
                    <div style="display:flex;align-items:center;gap:8px;font-size:13px" wire:key="sold-{{ $row['id'] }}">
                        <span style="flex:1">{{ $row['name'] }}</span>
                        <select {!! $field !!} @disabled(! $canGroup) wire:change="assignGroup({{ $row['id'] }}, $event.target.value)">
                            <option value="">No group</option>
                            @foreach ($groups as $group)<option value="{{ $group['id'] }}" @selected($row['group'] === $group['id'])>{{ $group['name'] }}</option>@endforeach
                        </select>
                    </div>
                @endforeach
            </div>
        @endif
    @endif
</div>
