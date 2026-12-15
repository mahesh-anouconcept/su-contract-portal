{{-- A block that did not save, Figma B-02 and B-24: the reason, or the other person's value beside what was typed. --}}
@if ($status !== null && $status['state'] !== 'saved')
    <div class="flex flex-col gap-2 rounded-lg bg-[#fdecec] px-3.5 py-3 text-sm leading-5 text-[#b42323]" role="alert" data-test="block-refused-{{ $type }}">
        <p class="flex items-start gap-2"><x-filament::icon icon="heroicon-o-exclamation-triangle" class="mt-0.5 size-4 shrink-0" />
            <span>
                @if ($status['state'] === 'conflict')
                    {{ $status['by'] ?? 'Someone else' }} changed “{{ $label }}”@if ($status['at']) at {{ $status['at'] }}@endif. What you typed is still in the fields above. Nothing of yours was saved.
                @else
                    {{ $status['message'] }} This block is not saved until it is fixed. Your other blocks are saved.
                @endif
            </span>
        </p>
        @if ($status['state'] === 'conflict')
            @if ($status['other'])
                <p class="rounded-md bg-white/70 px-2.5 py-1.5 text-[#344054]" data-test="block-other-value"><span class="font-medium">Their version:</span> {{ $status['other'] }}</p>
            @endif
            <div>
                <x-filament::button type="button" color="gray" size="sm" wire:click="reloadBlock('{{ $type }}')" data-test="reload-block">Reload this block</x-filament::button>
            </div>
        @endif
    </div>
@endif
