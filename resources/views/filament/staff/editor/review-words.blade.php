{{-- "In plain words": what people will experience once this is live, from the saved draft (ContractFlowSummary). --}}
<div class="mt-4 rounded-xl border border-[#e4e7ec] bg-white shadow-sm" data-test="review-words">
    <div class="flex items-center gap-3 border-b border-[#eef0f3] px-5 py-4">
        <x-filament::icon icon="heroicon-o-list-bullet" class="size-5 text-[#667085]" />
        <div>
            <p class="text-[15px] font-medium leading-5 text-[#0e1726]">In plain words</p>
            <p class="text-[13px] leading-[18px] text-[#667085]">What people will experience once this is live.</p>
        </div>
    </div>
    <ol class="flex flex-col gap-3 px-5 py-4">
        @foreach ($lines as $line)
            <li class="flex gap-3 text-sm leading-5 text-[#344054]"><span class="mt-px flex size-5 shrink-0 items-center justify-center rounded-full bg-[#f2f4f7] text-[11px] font-medium text-[#475467]">{{ $loop->iteration }}</span>{{ $line }}</li>
        @endforeach
    </ol>
</div>
