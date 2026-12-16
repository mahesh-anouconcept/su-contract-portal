{{-- Who can order, Figma B-08: one radio card per option. Saves to the draft as soon as one is chosen. --}}
<div class="grid gap-3 md:grid-cols-3" data-test="who-orders-cards" role="radiogroup" aria-label="Who can order">
    @foreach ($options as $value => [$title, $text])
        <label class="flex cursor-pointer items-start gap-2.5 rounded-xl border px-4 py-3 has-[:checked]:border-[#242256] has-[:checked]:bg-[#f1f1f7] border-[#e4e7ec]" data-option="{{ $value }}">
            <input type="radio" name="who_orders" value="{{ $value }}" wire:model.live="data.who_can_order.who_orders" class="mt-1 accent-[#242256]">
            <span class="flex flex-col gap-0.5"><span class="text-sm font-medium leading-5 text-[#0e1726]">{{ $title }}</span><span class="text-[13px] leading-[18px] text-[#475467]">{{ $text }}</span></span>
        </label>
    @endforeach
</div>
