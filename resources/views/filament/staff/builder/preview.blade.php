{{-- Live preview, Figma 15:1243: what a client person sees, drawn from the saved parts only, then the plain-English flow summary. --}}
<aside class="flex w-full flex-col gap-4 border-t border-[#e4e7ec] bg-white px-5 pb-6 pt-5 dark:border-white/10 dark:bg-gray-900 lg:w-[440px] lg:border-l lg:border-t-0" data-test="builder-preview">
    <div class="flex items-center gap-2"><h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">Live preview</h2>
        <span class="rounded-lg bg-[#eef0f3] p-[3px]"><span class="inline-flex h-[26px] items-center rounded-md bg-white px-2.5 text-xs font-medium leading-4 text-[#0e1726] shadow-[0_1px_2px_#1018280d]">Staff checkout</span></span>
    </div>
    <p class="text-xs font-medium leading-4 text-[#667085]">A sample person ordering. It shows your saved rules, so save a part to see it change.</p>
    <div class="overflow-hidden rounded-xl border border-[#e4e7ec] bg-[#f6f7f9]">
        <div class="flex h-11 items-center gap-2.5 px-4 text-[13px] font-medium leading-[18px] text-white" style="background: {{ $brand }}">
            <span class="flex size-6 items-center justify-center rounded-md bg-white text-xs" style="color: {{ $brand }}">{{ $initials }}</span><span class="flex-1">{{ $client }} · Uniform shop</span>
        </div>
        <div class="flex flex-col gap-3 p-4">
            @foreach ($lines as $line)
                <div class="flex items-center gap-2.5"><span class="flex size-9 items-center justify-center rounded-md bg-[#eef0f3] text-[#667085]"><x-filament::icon icon="heroicon-m-tag" class="size-3.5" /></span>
                    <span class="flex min-w-0 flex-1 flex-col"><span class="text-[13px] font-medium leading-[18px] text-[#0e1726]">{{ $line['name'] }}</span><span class="text-xs font-medium leading-4 text-[#667085]">{{ $line['meta'] }}</span></span><span class="text-[13px] font-medium leading-[18px] text-[#0e1726]">{{ $line['price'] }}</span></div>
            @endforeach
            <div class="flex flex-col gap-1.5 rounded-lg bg-[#eeeef8] p-3 text-[13px] leading-[18px] text-[#302d73]" data-test="preview-payer">
                @foreach ($payer as $row)<div class="flex"><span class="flex-1">{{ $row[0] }}</span><span>{{ $row[1] }}</span></div>@endforeach
            </div>
            @foreach ($fields as $field)
                <div class="flex flex-col gap-1.5"><span class="text-[13px] font-medium leading-[18px] text-[#0e1726]">{{ $field['label'] }}@if ($field['required']) <span class="text-[#b42323]">*</span>@endif</span><span class="flex h-9 items-center rounded-lg border border-[#d0d5dd] bg-white px-3 text-sm leading-5 text-[#667085]">{{ $field['type'] }}</span></div>
            @endforeach
            <div class="flex items-center gap-2 rounded-lg border border-[#e4e7ec] p-2.5 text-xs font-medium leading-4 text-[#475467]"><x-filament::icon icon="heroicon-m-map-pin" class="size-4 shrink-0" />{{ $delivery }}</div>
            <p class="flex items-center gap-1.5 text-xs font-medium leading-4 text-[#475467]"><x-filament::icon icon="heroicon-m-check-circle" class="size-3.5 text-[#2e9e57]" />{{ $approval }}</p>
            <span class="flex h-9 items-center justify-center rounded-lg text-sm font-medium leading-5 text-white" style="background: {{ $brand }}">Place order</span>
        </div>
    </div>
    <div class="flex flex-col gap-2.5 rounded-xl border border-[#e4e7ec] p-4" data-test="builder-flow">
        <h3 class="flex items-center gap-2 text-sm font-medium leading-5 text-[#0e1726] dark:text-white"><x-filament::icon icon="heroicon-m-bolt" class="size-4" />How this contract works</h3>
        @foreach ($flow as $i => $line)
            <p class="flex gap-2.5 text-[13px] leading-[18px] text-[#475467]"><span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-[#eef0f3] text-xs font-medium leading-4">{{ $i + 1 }}</span>{{ $line }}</p>
        @endforeach
    </div>
</aside>
