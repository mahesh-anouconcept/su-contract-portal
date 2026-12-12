{{-- Product media, Figma 18:288: main image 236 px, 112 px thumbnails, dashed add tile. Drag to reorder. Escaped output only. --}}
@php
    $images = $getLivewire()->screen()->images();
    $canUpload = \Illuminate\Support\Facades\Gate::allows('create', \App\Lunar\Models\Media::class);
    $canReorder = \Illuminate\Support\Facades\Gate::allows('Update:ProductImage');
    $canDelete = \Illuminate\Support\Facades\Gate::allows('Delete:ProductImage');
    $tile = 'relative flex items-center justify-center overflow-hidden rounded-[10px] border border-[#e4e7ec] bg-gradient-to-r from-[#f2f5fa] to-[#e3e8f0]';
@endphp
<section class="flex flex-col gap-3.5 rounded-xl border border-[#e4e7ec] bg-white p-5" data-test="product-media" aria-label="Media">
    <div class="flex items-center gap-2">
        <h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726]">Media</h2>
        @if ($canUpload)
            <button type="button" class="text-[13px] font-medium leading-[18px] text-[#2451c2]" wire:click="mountAction('addImages')" data-test="media-add-link">Add images</button>
        @endif
    </div>
    <div class="grid grid-cols-[236px_repeat(3,112px)] gap-3 max-sm:grid-cols-2">
        <div
            class="contents"
            @if ($canReorder && count($images) > 1) x-sortable x-on:end.stop="$wire.reorderImages($event.target.sortable.toArray())" data-sortable-animation-duration="150" @endif
        >
            @foreach ($images as $index => $image)
                <div
                    x-sortable-item="{{ $image['id'] }}"
                    @class([
                        'group',
                        $tile,
                        'size-[236px] row-span-2 border-2 border-[#242256]' => $index === 0,
                        'size-[112px]' => $index !== 0,
                        'cursor-grab' => $canReorder && count($images) > 1,
                    ])
                    data-test="product-image"
                >
                    @if ($image['url'])
                        <img src="{{ $image['url'] }}" alt="{{ $image['name'] }}" class="size-full object-contain p-3" draggable="false">
                    @else
                        <x-filament::icon icon="heroicon-o-photo" class="size-6 text-[#98a2b3]" />
                    @endif
                    @if ($index === 0)
                        <span class="absolute left-2 top-2 flex h-[22px] items-center rounded-md bg-[#0e1726] px-2 text-xs font-medium leading-4 text-white">Main image</span>
                    @endif
                    @if ($canDelete)
                        <button type="button" class="absolute right-1.5 top-1.5 hidden size-6 items-center justify-center rounded-md bg-white/90 text-[#b42323] shadow group-hover:flex" wire:click="deleteImage({{ $image['id'] }})" wire:confirm="Delete this image for good? The audit trail keeps a record." aria-label="Delete image {{ $image['name'] }}" data-test="image-delete">
                            <x-filament::icon icon="heroicon-m-trash" class="size-3.5" />
                        </button>
                    @endif
                </div>
            @endforeach
        </div>
        @if ($canUpload)
            <button type="button" class="flex size-[112px] flex-col items-center justify-center gap-1.5 rounded-[10px] border border-dashed border-[#d0d5dd] text-xs font-medium leading-4 text-[#475467]" wire:click="mountAction('addImages')" data-test="media-add-tile">
                <x-filament::icon icon="heroicon-o-arrow-up-tray" class="size-[18px]" />
                Add images
            </button>
        @endif
    </div>
    <p class="text-xs font-medium leading-4 text-[#667085]">Drag to reorder. The first image shows in lists and the shop. Images per colour appear when staff pick that colour.</p>
</section>
