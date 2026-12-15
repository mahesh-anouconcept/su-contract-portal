{{-- The open group's heading and tabs, Figma B-01. --}}
<div class="flex flex-col gap-1" data-test="editor-heading">
    <p class="text-xs font-medium uppercase leading-4 tracking-[0.5px] text-[#667085]">{{ $eyebrow }}</p>
    <h2 class="text-[22px] font-semibold leading-8 tracking-[-0.3px] text-[#0e1726] dark:text-white">{{ $title }}</h2>
    <p class="max-w-3xl text-sm leading-5 text-[#475467] dark:text-gray-400">{{ $description }}</p>
    @if ($tabs !== [])
        <div class="mt-3 flex gap-5 border-b border-[#e4e7ec]" role="tablist">
            @foreach ($tabs as $key => $label)
                <button type="button" role="tab" wire:click="setTab('{{ $key }}')" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" data-test="tab-{{ $key }}"
                    class="-mb-px border-b-2 pb-2.5 text-sm font-medium leading-5 {{ $tab === $key ? 'border-[#242256] text-[#0e1726]' : 'border-transparent text-[#667085] hover:text-[#0e1726]' }}">{{ $label }}</button>
            @endforeach
        </div>
    @endif
</div>
