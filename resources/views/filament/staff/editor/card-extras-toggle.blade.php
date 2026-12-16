{{-- Card for extras, Figma B-09: the label and helper on the left, the switch on the right. --}}
<div class="flex items-center gap-4" data-test="card-extras-toggle">
    <span class="flex min-w-0 flex-1 flex-col"><span class="text-sm font-medium leading-5 text-[#0e1726]">Allow card payments for extras</span><span class="text-[13px] leading-[18px] text-[#475467]">Uses Stripe at checkout.</span></span>
    <button type="button" role="switch" aria-checked="{{ $on ? 'true' : 'false' }}" wire:click="toggleCardExtras" @class(['relative h-6 w-11 shrink-0 rounded-full transition', 'bg-[#242256]' => $on, 'bg-[#d0d5dd]' => ! $on])><span @class(['absolute top-0.5 size-5 rounded-full bg-white shadow transition-all', 'left-[22px]' => $on, 'left-0.5' => ! $on])></span></button>
</div>
