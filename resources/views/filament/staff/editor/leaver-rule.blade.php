{{-- Leaver rule, Figma B-06: a placeholder. There is no stored setting yet, so nothing here saves. --}}
<div class="flex flex-col gap-3" data-test="placeholder-leaver-rule">
    <label class="flex flex-col gap-1.5 text-sm font-medium text-[#0e1726]">When someone leaves <x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">Coming later</x-filament::badge>
        <select disabled aria-disabled="true" class="h-10 cursor-not-allowed rounded-lg border border-[#e4e7ec] bg-[#f6f7f9] px-3 text-sm font-normal text-[#98a2b3]"><option>Cancel their open orders and release their allowance</option></select>
    </label>
    <p class="flex items-center gap-2 rounded-lg bg-[#eef4ff] px-3.5 py-2.5 text-[13px] leading-[18px] text-[#2451c2]"><x-filament::icon icon="heroicon-o-information-circle" class="size-4 shrink-0" />When a manager leaves, their approvals go up to the parent manager, then the main admin, then Southern Uniforms.</p>
    <p class="flex items-center gap-2 rounded-lg bg-[#fff8eb] px-3.5 py-2.5 text-[13px] leading-[18px] text-[#a15c07]"><x-filament::icon icon="heroicon-o-exclamation-triangle" class="size-4 shrink-0" />The last main admin can only leave once a successor is named. Southern Uniforms staff may override this; the contract hub then shows a banner until a new main admin is set.</p>
</div>
