{{-- New contract, Figma B-19: name it, choose defaults or a copy, then create the draft and open the builder. Text is escaped. --}}
<div class="mx-auto flex w-full max-w-[860px] flex-col gap-5 pt-6" data-test="new-contract">
    <div class="flex flex-col gap-1">
        <h1 class="text-2xl font-semibold leading-8 tracking-[-0.4px] text-[#0e1726] dark:text-white">New contract</h1>
        <p class="text-sm leading-5 text-[#475467]">Name it, then choose how to start. The contract starts as a draft. Nothing is sent to anyone until you publish.</p>
    </div>

    <div class="grid gap-5 rounded-xl border border-[#e4e7ec] bg-white p-5 shadow-sm md:grid-cols-2 dark:border-white/10 dark:bg-gray-900">
        <label class="flex flex-col gap-1.5 text-sm font-medium text-[#0e1726] dark:text-white">Client legal name
            <input type="text" wire:model="clientName" maxlength="120" placeholder="Bayside Schools Ltd" class="h-9 rounded-lg border border-[#d0d5dd] px-3 text-sm font-normal" data-test="client-name">
            <span class="text-xs font-normal text-[#667085]">Clients see this name.</span>
            @isset($errors['clientName'])<span class="text-xs font-normal text-[#b42323]" data-test="error-client-name">{{ $errors['clientName'] }}</span>@endisset
        </label>
        <label class="flex flex-col gap-1.5 text-sm font-medium text-[#0e1726] dark:text-white">Internal label
            <input type="text" wire:model.live.blur="label" maxlength="120" placeholder="Bayside Schools · 2027 uniforms" class="h-9 rounded-lg border px-3 text-sm font-normal {{ $labelError || isset($errors['label']) ? 'border-[#d93d3d]' : 'border-[#d0d5dd]' }}" data-test="label">
            <span class="text-xs font-normal text-[#667085]">Staff only. Must be unique; one client may hold two contracts.</span>
            @if ($labelError || isset($errors['label']))<span class="text-xs font-normal text-[#b42323]" data-test="error-label">{{ $labelError ?? $errors['label'] }}</span>@endif
        </label>
    </div>

    <h2 class="pt-1 text-base font-semibold text-[#0e1726] dark:text-white">How do you want to start?</h2>

    <div class="grid items-stretch gap-4 md:grid-cols-2">
        <label @class(['flex cursor-pointer flex-col gap-3 rounded-xl border-2 p-5', 'border-[#242256] bg-[#eeeef8]' => $mode === 'defaults', 'border-[#e4e7ec] bg-white' => $mode !== 'defaults']) data-test="start-defaults">
            <span class="flex items-center gap-2.5 text-[15px] font-semibold text-[#0e1726]">
                <input type="radio" wire:model.live="mode" value="defaults" @checked($mode === 'defaults') class="size-4"><x-filament::icon icon="heroicon-o-bolt" class="size-4" />Start with defaults
            </span>
            <span class="text-sm leading-5 text-[#475467]">Every required block starts filled in. You only add what is unique to this client.</span>
            <ul class="flex flex-col gap-1.5 text-[13px] leading-[18px] text-[#344054]">
                @foreach (['2 levels: head office and branch · no limits', 'People order for themselves · no approvals', 'Delivery to the person’s branch · home delivery off', 'Returns within 30 days · invoices every 30 days', 'Seeded roles: Standard staff and Branch manager'] as $line)
                    <li class="flex items-center gap-2"><x-filament::icon icon="heroicon-m-check" class="size-3.5 text-[#475467]" />{{ $line }}</li>
                @endforeach
            </ul>
            <p class="flex gap-2 rounded-lg bg-[#eef4ff] px-3 py-2.5 text-[13px] leading-[18px] text-[#2451c2]"><x-filament::icon icon="heroicon-o-information-circle" class="mt-0.5 size-4 shrink-0" />Still to fill in: ABN and contact, who pays, payment terms and invoice recipient.</p>
        </label>

        <label @class(['flex cursor-pointer flex-col gap-3 rounded-xl border-2 p-5', 'border-[#242256] bg-[#eeeef8]' => $mode === 'copy', 'border-[#e4e7ec] bg-white' => $mode !== 'copy']) data-test="start-copy">
            <span class="flex items-center gap-2.5 text-[15px] font-semibold text-[#0e1726]">
                <input type="radio" wire:model.live="mode" value="copy" @checked($mode === 'copy') class="size-4"><x-filament::icon icon="heroicon-o-document-duplicate" class="size-4" />Copy from a contract
            </span>
            <span class="text-sm leading-5 text-[#475467]">Start from another contract’s set-up. You need access to both contracts.</span>
                <span class="flex flex-col gap-1.5 text-sm font-medium text-[#0e1726]">Copy from
                    <select wire:model="sourceId" @disabled($mode !== 'copy') class="h-9 rounded-lg border border-[#d0d5dd] px-3 text-sm font-normal disabled:bg-[#f2f4f7] disabled:text-[#98a2b3]" data-test="copy-source">
                        <option value="">Choose a contract</option>
                        @foreach ($this->sources() as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </select>
                    @isset($errors['sourceId'])<span class="flex gap-2 rounded-lg bg-[#fdecec] px-3 py-2.5 text-[13px] font-normal leading-[18px] text-[#b42323]" data-test="error-source"><x-filament::icon icon="heroicon-o-lock-closed" class="mt-0.5 size-4 shrink-0" />{{ $errors['sourceId'] }}</span>@endisset
                </span>
            <p class="text-[13px] leading-[18px]"><span class="font-medium text-[#1f7a42]">Copied</span><br><span class="text-[#344054]">Rules, products, prices, allowance groups and rules, role templates</span></p>
            <p class="text-[13px] leading-[18px]"><span class="font-medium text-[#b42323]">Never copied</span><br><span class="text-[#344054]">People, accounts, addresses and orders</span></p>
            <p class="text-xs leading-4 text-[#667085]">The copy is recorded in the activity log.</p>
        </label>
    </div>

    <div class="flex justify-end gap-2.5">
        <a href="{{ \App\Filament\Staff\Pages\ContractList::getUrl() }}" class="inline-flex h-10 items-center rounded-lg border border-[#d0d5dd] bg-white px-4 text-sm font-medium text-[#0e1726]" data-test="cancel">Cancel</a>
        <button type="button" wire:click="create" class="inline-flex h-10 items-center gap-2 rounded-lg bg-[#242256] px-4 text-sm font-medium text-white" data-test="create"><x-filament::icon icon="heroicon-m-arrow-right" class="size-4" />Create draft and open the builder</button>
    </div>
</div>
