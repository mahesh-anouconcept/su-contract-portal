{{-- The Blueprint check: what the contract still needs before it can go live (the same list publishing uses). --}}
<section class="mt-2 rounded-[14px] border border-[#e6e6ee] bg-white px-3.5 py-3 dark:bg-gray-900" data-test="blueprint-check" aria-labelledby="blueprint-check-title">
    <h2 id="blueprint-check-title" class="mb-2 flex items-center gap-1.5 text-[13px] font-semibold uppercase tracking-[0.06em] text-[#6b6b80]">Blueprint check
        <span class="inline-flex size-4 cursor-help items-center justify-center rounded-full border border-[#b9b9c9] text-[10px] font-bold normal-case text-[#6b6b80]" tabindex="0" role="img" aria-label="What this contract still needs before it can be published." x-tooltip="{ content: 'What this contract still needs before it can be published.', theme: $store.theme }">i</span>
    </h2>
    @if ($check === [])
        <p class="text-[13px] text-[#16a34a]">Nothing is missing.</p>
    @else
        <ul class="flex flex-col gap-1 text-[13px] text-[#1d1d2b] dark:text-white">
            @foreach ($check as $item)
                <li><span class="font-semibold">{{ $item['part'] }}:</span> {{ implode(' ', $item['reasons']) }}</li>
            @endforeach
        </ul>
    @endif
</section>
