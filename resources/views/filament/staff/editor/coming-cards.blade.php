{{-- Choices the frame shows with no setting behind them: disabled, none chosen, nothing saved. --}}
<div class="flex flex-col gap-3" data-test="reserved-{{ $key }}">
    <div @class(['grid gap-3', 'sm:grid-cols-2' => $columns === 2, 'sm:grid-cols-3' => $columns === 3])>
        @foreach ($options as [$title, $text])
            <label class="flex cursor-not-allowed items-start gap-2.5 rounded-xl border border-[#e4e7ec] bg-[#fafbfc] px-4 py-3 opacity-80">
                <input type="radio" disabled class="mt-1">
                <span class="flex flex-col gap-0.5"><span class="text-sm font-medium leading-5 text-[#344054]">{{ $title }}</span><span class="text-[13px] leading-[18px] text-[#667085]">{{ $text }}</span></span>
            </label>
        @endforeach
    </div>
    @if ($note)
        <p class="text-[13px] leading-[18px] text-[#475467]">{{ $note }}</p>
    @endif
</div>
