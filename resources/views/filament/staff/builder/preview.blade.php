{{-- Live preview, Figma 15:1243: what a client person sees, drawn from the saved parts only, then the plain-English flow summary. --}}
<aside x-data="{ view: 'staff' }" class="flex w-full flex-col gap-4 border-t border-[#e4e7ec] bg-white px-5 pb-6 pt-5 dark:border-white/10 dark:bg-gray-900 lg:w-[440px] lg:border-l lg:border-t-0" data-test="builder-preview">
    <div class="flex items-center gap-2"><h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">Live preview</h2>
        <span class="flex rounded-lg bg-[#eef0f3] p-[3px]" role="tablist">
            <button type="button" role="tab" x-on:click="view = 'staff'" :class="view === 'staff' ? 'bg-white text-[#0e1726] shadow-[0_1px_2px_#1018280d]' : 'text-[#667085]'" class="inline-flex h-[26px] items-center rounded-md px-2.5 text-xs font-medium leading-4">Staff checkout</button>
            <button type="button" role="tab" x-on:click="view = 'admin'" :class="view === 'admin' ? 'bg-white text-[#0e1726] shadow-[0_1px_2px_#1018280d]' : 'text-[#667085]'" class="inline-flex h-[26px] items-center rounded-md px-2.5 text-xs font-medium leading-4">Admin view</button>
        </span>
    </div>
    <p class="text-xs font-medium leading-4 text-[#667085]">A sample person ordering. It shows your saved rules, so save a part to see it change.</p>
    <div x-show="view === 'admin'" x-cloak class="flex flex-col gap-2 rounded-xl border border-[#e4e7ec] bg-[#f6f7f9] p-4 text-[13px] leading-[18px] text-[#475467]" data-test="preview-admin">
        @if ($todo === [])
            <p class="flex items-center gap-1.5"><x-filament::icon icon="heroicon-m-check-circle" class="size-4 text-[#2e9e57]" />Every part is complete. This contract is ready to publish.</p>
        @else
            <p class="font-medium text-[#0e1726]">Still to finish before this contract can go live:</p>
            @foreach ($todo as $name)<p class="flex items-center gap-1.5"><x-filament::icon icon="heroicon-m-exclamation-triangle" class="size-4 text-[#d9930d]" />{{ $name }}</p>@endforeach
        @endif
    </div>
    <div x-show="view === 'staff'" class="overflow-hidden rounded-xl border border-[#e4e7ec] bg-[#f6f7f9]">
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
            <div class="flex items-center gap-2 rounded-lg border border-[#e4e7ec] bg-white p-2.5 text-xs font-medium leading-4 text-[#475467]"><x-filament::icon icon="heroicon-m-map-pin" class="size-4 shrink-0" /><span class="flex-1">{{ $delivery }}</span><x-filament::icon icon="heroicon-m-lock-closed" class="size-3.5 shrink-0 text-[#98a2b3]" /></div>
            <p class="flex items-center gap-1.5 text-xs font-medium leading-4 text-[#475467]"><x-filament::icon icon="heroicon-m-check-circle" class="size-3.5 text-[#2e9e57]" />{{ $approval }}</p>
            <span class="flex h-9 items-center justify-center rounded-lg text-sm font-medium leading-5 text-white" style="background: {{ $brand }}">Place order{{ $toPay === null ? '' : ' · '.$toPay.' to pay' }}</span>
        </div>
    </div>
    @if ($structure !== null)
        <div class="flex flex-col gap-3 rounded-xl border border-[#e4e7ec] bg-white p-5" data-test="builder-structure">
            <h3 class="text-[15px] font-semibold leading-[22px] text-[#0e1726]">What {{ $structure['client'] }} sees</h3>
            <p class="text-xs leading-4 text-[#667085]">As the main admin, they see these levels and limits when they build the tree.</p>
            <div class="flex flex-wrap items-center gap-1.5">
                @foreach ($structure['chain'] as $i => $name)
                    @if ($i > 0)<x-filament::icon icon="heroicon-m-chevron-right" class="size-3 text-[#98a2b3]" />@endif
                    <span @class(['inline-flex h-[22px] items-center rounded-full px-2 text-xs font-medium', 'bg-[#eeeef8] text-[#302d73]' => $i === 0, 'bg-[#eef0f3] text-[#475467]' => $i > 0])>{{ $name }}</span>
                @endforeach
            </div>
            @foreach ($structure['facts'] as $i => $fact)
                <p class="flex gap-2.5 text-[13px] leading-[18px] text-[#475467]"><span class="flex size-[18px] shrink-0 items-center justify-center rounded-full bg-[#eef0f3] text-[11px] font-medium">{{ $i + 1 }}</span>{{ $fact }}</p>
            @endforeach
            <span class="inline-flex w-fit items-center gap-2 rounded-lg bg-[#eef0f3] px-2.5 py-2 text-xs font-medium text-[#475467]"><x-filament::icon icon="heroicon-m-users" class="size-3.5" />{{ $structure['hint'] }}</span>
        </div>
    @endif
    <div class="flex flex-col gap-2.5 rounded-xl border border-[#e4e7ec] p-4" data-test="builder-flow">
        <h3 class="flex items-center gap-2 text-sm font-medium leading-5 text-[#0e1726] dark:text-white"><x-filament::icon icon="heroicon-m-bolt" class="size-4" />How this contract works</h3>
        @foreach ($flow as $i => $line)
            <p class="flex gap-2.5 text-[13px] leading-[18px] text-[#475467]"><span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-[#eef0f3] text-xs font-medium leading-4">{{ $i + 1 }}</span>{{ $line }}</p>
        @endforeach
    </div>
</aside>
