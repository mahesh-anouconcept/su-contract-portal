{{-- Product options, Figma 18:335: one row per option with its values as chips. Escaped output only. --}}
@php
    $options = $getLivewire()->screen()->options();
    $optionsUrl = \App\Filament\Staff\Pages\ProductOptionsPage::canAccess() ? \App\Filament\Staff\Pages\ProductOptionsPage::getUrl() : null;
@endphp
<section class="flex flex-col gap-3.5 rounded-xl border border-[#e4e7ec] bg-white p-5" data-test="product-options" aria-label="Options">
    <div class="flex items-center gap-2">
        <h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726]">Options</h2>
        @if ($optionsUrl)<a href="{{ $optionsUrl }}" class="text-[13px] font-medium leading-[18px] text-[#2451c2]" data-test="option-add">Add option</a>@endif
    </div>
    @forelse ($options as $option)
        <div class="flex items-start gap-3 rounded-[10px] border border-[#e4e7ec] p-3" data-test="product-option">
            <div class="flex min-w-0 flex-1 flex-col gap-2">
                <p class="text-[13px] font-medium leading-[18px] text-[#0e1726]">{{ $option['name'] }}</p>
                <div class="flex flex-wrap gap-1.5">
                    @foreach ($option['values'] as $index => $value)
                        <span class="flex h-[26px] items-center gap-1.5 rounded-md bg-[#eef0f3] px-2 text-xs font-medium leading-4 text-[#0e1726]">
                            @if (in_array(mb_strtolower($option['name']), ['colour', 'color'], true))<span class="size-3 rounded-full border border-[#d0d5dd] {{ $option['swatches'][$index] === null ? 'bg-[#98a2b3]' : '' }}" @if ($option['swatches'][$index] !== null) style="background: {{ $option['swatches'][$index] }}" @endif data-test="swatch"></span>@endif{{ $value }}
                        </span>
                    @endforeach
                </div>
            </div>
            @if (\Illuminate\Support\Facades\Gate::allows('Manage:ProductOptionValues'))<button type="button" wire:click="mountAction('editOption', {{ \Illuminate\Support\Js::from(['option' => $option['id']]) }})" class="flex h-[30px] items-center rounded-md px-2.5 text-[13px] font-medium leading-[18px] text-[#0e1726]" data-test="option-edit">Edit</button>@endif
        </div>
    @empty
        <p class="text-[13px] leading-[18px] text-[#667085]">No options yet. Add variants and choose their size and colour.</p>
    @endforelse
</section>
