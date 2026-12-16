{{-- Delivery choices and default, Figma B-10: the home delivery switch, the default destination cards and a preview of what people see. --}}
@php($default = $this->data['delivery']['default_destination'] ?? 'branch')
<div class="flex flex-col gap-4" data-test="delivery-choices">
    <div class="flex items-center gap-4 border-b border-[#eef0f3] pb-4">
        <span class="flex min-w-0 flex-1 flex-col"><span class="text-sm font-medium leading-5 text-[#0e1726]">Allow home delivery</span><span class="text-[13px] leading-[18px] text-[#475467]">Off by default. On: people may add a home address and choose it at checkout.</span></span>
        @if ($home)<x-filament::badge color="primary" size="sm" data-test="changed-from-default">Changed from default</x-filament::badge>@endif
        <button type="button" role="switch" aria-checked="{{ $home ? 'true' : 'false' }}" wire:click="setHomeDelivery({{ $home ? 'false' : 'true' }})" data-test="home-delivery-switch" @class(['relative h-6 w-11 shrink-0 rounded-full transition', 'bg-[#242256]' => $home, 'bg-[#d0d5dd]' => ! $home])><span @class(['absolute top-0.5 size-5 rounded-full bg-white shadow transition-all', 'left-[22px]' => $home, 'left-0.5' => ! $home])></span></button>
    </div>
    <p class="text-sm font-medium text-[#0e1726]">Default destination</p>
    <div class="grid gap-3 md:grid-cols-2" data-test="default-destination">
        <label class="flex cursor-pointer items-start gap-2.5 rounded-xl border border-[#e4e7ec] px-4 py-3 has-[:checked]:border-[#242256] has-[:checked]:bg-[#f1f1f7]"><input type="radio" name="default_destination" value="branch" @checked($default === 'branch') wire:model.live="data.delivery.default_destination" class="mt-1 accent-[#242256]"><span class="flex flex-col gap-0.5"><span class="text-sm font-medium text-[#0e1726]">The person’s campus</span><span class="text-[13px] text-[#475467]">Each person’s own campus address.</span></span></label>
        <label class="flex cursor-not-allowed items-start gap-2.5 rounded-xl border border-[#e4e7ec] bg-[#f6f7f9] px-4 py-3" data-test="placeholder-head-office-default"><input type="radio" disabled aria-disabled="true" class="mt-1"><span class="flex flex-col gap-0.5"><span class="flex items-center gap-2 text-sm font-medium text-[#98a2b3]">Head office <x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">Coming later</x-filament::badge></span><span class="text-[13px] text-[#98a2b3]">All orders go to head office first.</span></span></label>
    </div>
    <p class="text-[13px] leading-[18px] text-[#475467]">Sub-agents always deliver to their own business address. With home delivery off, nobody can enter a home address and orders go to the default destination.</p>
    @if ($home)
        <div class="flex flex-col gap-3 rounded-xl bg-[#f6f7f9] p-4" data-test="home-delivery-preview">
            <p class="text-xs font-semibold uppercase tracking-wide text-[#667085]">When home delivery is on, people see</p>
            <div class="grid gap-3 md:grid-cols-2">
                <div class="flex flex-col gap-2 rounded-xl border border-[#e4e7ec] bg-white p-4"><p class="text-[13px] text-[#667085]">My profile</p><div class="flex items-center gap-3 rounded-lg bg-[#eef4ff] px-3 py-2.5"><span class="min-w-0 flex-1"><span class="block text-sm font-medium text-[#2451c2]">Add your delivery address</span><span class="block text-[13px] text-[#2451c2]">So orders can come to your home. You can skip this.</span></span><span class="rounded-lg border border-[#d0d5dd] bg-white px-3 py-1.5 text-sm font-medium text-[#0e1726]">Add address</span></div><p class="text-[13px] text-[#667085]">A soft reminder. It stops once a home address is saved.</p></div>
                <div class="flex flex-col gap-2 rounded-xl border border-[#e4e7ec] bg-white p-4"><p class="text-[13px] text-[#667085]">Checkout · Deliver to</p><div class="rounded-lg border-2 border-[#242256] bg-[#f1f1f7] px-3 py-2"><p class="text-sm font-medium text-[#0e1726]">{{ $campus }}</p><p class="text-[13px] text-[#475467]">{{ $campusAddress }} · default</p></div><div class="rounded-lg border border-[#e4e7ec] px-3 py-2"><p class="text-sm font-medium text-[#0e1726]">Home</p><p class="text-[13px] text-[#475467]">No address yet</p></div><p class="flex items-center gap-1.5 text-[13px] font-medium text-[#2451c2]" aria-hidden="true" data-test="preview-add-home-address"><x-filament::icon icon="heroicon-m-plus" class="size-3.5" />Add a home address</p></div>
            </div>
        </div>
    @endif
    <p class="flex items-center gap-2 rounded-lg bg-[#eef4ff] px-3.5 py-2.5 text-[13px] leading-[18px] text-[#2451c2]"><x-filament::icon icon="heroicon-o-information-circle" class="size-4 shrink-0" />On a live contract, narrowing the choices makes open carts choose again. Placed orders keep their address.</p>
</div>
