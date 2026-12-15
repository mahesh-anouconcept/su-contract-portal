{{-- User limits, Figma B-06: read only here. They are set in Accounts and access. --}}
<div class="flex flex-col gap-3" data-test="user-limits">
    <div class="grid gap-3 md:grid-cols-3">
        <div class="rounded-lg bg-[#f6f7f9] px-4 py-3"><p class="text-lg font-semibold text-[#0e1726]">{{ number_format($limits['users']) }}{{ $limits['max_users'] === null ? '' : ' of '.number_format($limits['max_users']) }}</p><p class="text-[13px] text-[#475467]">{{ $limits['max_users'] === null ? 'users, no limit' : 'users in the whole contract' }}</p></div>
        <div class="rounded-lg bg-[#f6f7f9] px-4 py-3"><p class="text-lg font-semibold text-[#0e1726]">{{ number_format($limits['branches']) }}{{ $limits['max_branches'] === null ? '' : ' of '.number_format($limits['max_branches']) }}</p><p class="text-[13px] text-[#475467]">{{ $limits['max_branches'] === null ? 'branches, no limit' : 'branches' }}</p></div>
        <div class="rounded-lg bg-[#f6f7f9] px-4 py-3" data-test="placeholder-fullest-branch"><p class="text-lg font-semibold text-[#98a2b3]">—</p><p class="flex items-center gap-2 text-[13px] text-[#475467]">users in the fullest branch <x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">Coming later</x-filament::badge></p></div>
    </div>
    <button type="button" wire:click="goTo('accounts')" class="self-start text-[13px] font-medium text-[#2451c2] hover:underline" data-test="change-limits">Change limits in Accounts and access → Levels and limits</button>
</div>
