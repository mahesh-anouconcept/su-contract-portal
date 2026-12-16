{{-- Column 2: this contract's blueprint, grouped by the nine parts. Each part is a drop zone. --}}
<section data-test="blueprint-canvas">
    <h2 class="mb-3 text-[13px] font-semibold uppercase tracking-[0.06em] text-[#6b6b80]">This contract’s blueprint</h2>
    @foreach ($parts as $part)
        <div class="mb-3 rounded-[14px] border border-[#e6e6ee] bg-white px-3.5 py-3 dark:bg-gray-900" data-part="{{ $part['part'] }}"
            x-data="{ hot: false }"
            @if ($canEdit)
                x-on:dragover.prevent="hot = true" x-on:dragleave="hot = false"
                x-on:drop.prevent="hot = false; const d = JSON.parse($event.dataTransfer.getData('text/plain') || '{}'); if (d.source && (d.part === null || d.part === '{{ $part['part'] }}')) { $wire.addBlock('{{ $part['part'] }}', d.source) } else if (d.key && d.part === '{{ $part['part'] }}') { $wire.dropBlock('{{ $part['part'] }}', d.key, {{ count($part['cards']) }} - 1) }"
            @endif>
            <div class="mb-2 flex items-center gap-2 font-semibold text-[#1d1d2b] dark:text-white">
                {{ $part['label'] }}
                <span class="inline-flex size-4 cursor-help items-center justify-center rounded-full border border-[#b9b9c9] text-[10px] font-bold text-[#6b6b80]" tabindex="0" role="img" aria-label="{{ $part['description'] }}" x-tooltip="{ content: @js($part['description']), theme: $store.theme }">i</span>
                @if ($canEdit)
                    <select class="ml-auto rounded-lg border border-[#e6e6ee] py-1 pl-2 pr-7 text-xs font-medium" aria-label="Add to {{ $part['label'] }}" data-add-to="{{ $part['part'] }}"
                        x-on:change="if ($event.target.value) { $wire.addBlock('{{ $part['part'] }}', $event.target.value); $event.target.value = '' }">
                        <option value="">Add to this part</option>
                        <option value="new">New block of your own</option>
                        @foreach ($ready as $block)
                            @if ($block['part'] === $part['part'])
                                <option value="ready:{{ $block['type'] }}">{{ $block['label'] }}</option>
                            @endif
                        @endforeach
                        @foreach ($yours as $block)
                            <option value="library:{{ $block['id'] }}">{{ $block['name'] }} (yours)</option>
                        @endforeach
                    </select>
                @endif
            </div>
            <div class="flex min-h-[44px] flex-wrap gap-2 rounded-[10px] border-2 p-1" x-bind:class="hot ? 'border-[#242256] bg-[#efeefa]' : 'border-transparent'">
                @forelse ($part['cards'] as $index => $card)
                    <div @class([
                            'flex min-w-[200px] flex-col gap-1 rounded-[11px] border bg-white px-3 py-2.5 dark:bg-gray-800',
                            'border-[#242256] shadow-[0_0_0_3px_rgba(36,34,86,.12)]' => $card['selected'],
                            'border-[#7c78d8] bg-[#f7f6ff]' => ! $card['selected'] && $card['lit'],
                            'border-[#e6e6ee]' => ! $card['selected'] && ! $card['lit'],
                        ])
                        data-card="{{ $card['key'] }}"
                        @if ($canEdit && ! $card['pending'])
                            draggable="true" x-on:dragstart="$event.dataTransfer.setData('text/plain', @js(json_encode(['key' => $card['key'], 'part' => $part['part']])))"
                            x-on:dragover.prevent x-on:drop.prevent.stop="hot = false; const d = JSON.parse($event.dataTransfer.getData('text/plain') || '{}'); if (d.key && d.part === '{{ $part['part'] }}') { $wire.dropBlock('{{ $part['part'] }}', d.key, {{ $index }}) } else if (d.source && (d.part === null || d.part === '{{ $part['part'] }}')) { $wire.addBlock('{{ $part['part'] }}', d.source) }"
                        @endif>
                        <div class="flex items-center gap-1.5">
                            <span class="flex size-[30px] shrink-0 items-center justify-center rounded-lg bg-[#efeefa] text-[#242256]"><x-filament::icon :icon="$card['icon']" class="size-4" /></span>
                            @if ($card['pending'])
                                <span class="flex-1 text-left text-[13px] font-semibold text-[#1d1d2b] dark:text-white">{{ $card['name'] }} <span class="font-normal text-[#6b6b80]">(not saved yet)</span></span>
                            @else
                                <button type="button" wire:click="select('{{ $part['part'] }}', '{{ $card['key'] }}')" aria-label="Open the {{ $card['name'] }} block in {{ $card['part'] }}" class="flex-1 text-left text-[13px] font-semibold text-[#1d1d2b] dark:text-white" data-open-block="{{ $card['key'] }}">{{ $card['name'] }}</button>
                                @if ($canEdit)
                                    <button type="button" wire:click="moveBlock('{{ $part['part'] }}', '{{ $card['key'] }}', -1)" @disabled($index === 0) aria-label="Move {{ $card['name'] }} up" title="Move up" class="rounded p-0.5 text-[#6b6b80] hover:bg-[#f6f6f9] disabled:opacity-30"><x-filament::icon icon="heroicon-m-chevron-up" class="size-4" /></button>
                                    <button type="button" wire:click="moveBlock('{{ $part['part'] }}', '{{ $card['key'] }}', 1)" @disabled($index === count($part['cards']) - 1) aria-label="Move {{ $card['name'] }} down" title="Move down" class="rounded p-0.5 text-[#6b6b80] hover:bg-[#f6f6f9] disabled:opacity-30"><x-filament::icon icon="heroicon-m-chevron-down" class="size-4" /></button>
                                @endif
                            @endif
                        </div>
                        @if ($card['chips'] !== [])
                            <div class="flex flex-wrap gap-1">
                                @foreach ($card['chips'] as $chip)
                                    <span class="rounded-full bg-[#eef6ff] px-2 py-px text-[11px] text-[#1d4ed8]">{{ $chip['text'] }}</span>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @empty
                    <span class="self-center pl-1.5 text-xs text-[#6b6b80]">Drop a block here</span>
                @endforelse
            </div>
        </div>
    @endforeach
</section>
