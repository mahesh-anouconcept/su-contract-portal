{{-- Allowance groups and entitlements, Figma B-08: who gets what, with one inline row to add a group and one to add a "who". --}}
<div class="flex flex-col gap-3" data-test="entitlements" x-data="{ group: false, rule: false }" x-on:open-add-group.window="group = true; $nextTick(() => $refs.groupName?.focus())">
    <div class="overflow-hidden rounded-lg border border-[#e4e7ec]">
        <table class="w-full text-left text-[13px] leading-[18px]" data-test="entitlement-rows">
            <thead><tr class="bg-[#f9fafb] text-xs font-medium text-[#667085]"><th class="px-3 py-2">Who</th><th class="px-3 py-2">Allowance group</th><th class="px-3 py-2">Starter</th><th class="px-3 py-2">Each period</th><th class="px-3 py-2"></th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr class="border-t border-[#eef0f3]">
                        <td class="px-3 py-2.5 font-medium text-[#0e1726]">{{ $row['who'] }}</td>
                        <td class="px-3 py-2.5 text-[#475467]">{{ $row['name'] }}</td>
                        <td class="px-3 py-2.5 text-[#475467]">{{ $row['starter'] === null ? '—' : $row['starter'].' '.($row['starter'] === 1 ? 'item' : 'items') }}</td>
                        <td class="px-3 py-2.5 text-[#475467]">{{ $row['replacement'] === null ? '—' : $row['replacement'].' '.($row['replacement'] === 1 ? 'item' : 'items') }}</td>
                        <td class="px-3 py-2.5 text-right">@if ($canSet && $row['key'] !== '')<button type="button" wire:click="removeAllowanceRule({{ $row['group'] }}, @js($row['key']))" wire:confirm="Remove this entitlement?" class="text-xs font-medium text-[#667085] hover:text-[#b42318]" data-test="remove-rule-{{ $row['group'] }}">Remove</button>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-3 py-4 text-[#667085]">No allowance groups yet. Add a group, for example “Tops”.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="text-[13px] text-[#475467]">“Who” matches the staff details from People. The most specific matching entitlement applies. Amounts are items, not dollars.</p>
    @if ($canSet)
        <div class="flex flex-wrap gap-4">
            <button type="button" x-show="! group" x-on:click="group = true; $nextTick(() => $refs.groupName.focus())" class="flex items-center gap-2 text-[13px] font-medium text-[#2451c2] hover:underline" data-test="add-group-link"><x-filament::icon icon="heroicon-m-plus" class="size-3.5" />Add a group</button>
            @if ($groups !== [])
                <button type="button" x-show="! rule" x-on:click="rule = true" class="flex items-center gap-2 text-[13px] font-medium text-[#2451c2] hover:underline" data-test="add-rule-link"><x-filament::icon icon="heroicon-m-plus" class="size-3.5" />Add who gets what</button>
            @endif
        </div>
        <form x-show="group" x-cloak wire:submit="addAllowanceGroupInline" x-on:keydown.escape="group = false" class="flex flex-col gap-2" data-test="add-group-row">
            <input type="text" x-ref="groupName" wire:model="newGroupName" maxlength="60" placeholder="Group name, for example Tops, then Enter" aria-label="Group name" class="h-9 rounded-lg border border-[#d0d5dd] px-3 text-sm">
            @error('newGroupName')<span class="text-xs text-[#b42318]">{{ $message }}</span>@enderror
            <div class="flex flex-wrap gap-x-4 gap-y-1">
                @foreach ($products as $id => $name)
                    <label class="flex items-center gap-1.5 text-[13px] text-[#344054]"><input type="checkbox" wire:model="newGroupProducts" value="{{ $id }}" class="rounded">{{ $name }}</label>
                @endforeach
            </div>
            <div><button type="submit" class="h-9 rounded-lg bg-[#242256] px-3.5 text-sm font-medium text-white">Add group</button></div>
        </form>
        <form x-show="rule" x-cloak wire:submit="addAllowanceRuleInline" x-on:keydown.escape="rule = false" class="flex flex-col gap-2" data-test="add-rule-row">
            <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
                <select wire:model="ruleGroup" aria-label="Allowance group" class="su-select h-9 min-w-0 rounded-lg border border-[#d0d5dd] px-2 text-sm"><option value="">Group</option>@foreach ($groups as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
                <select wire:model="ruleDepartment" aria-label="Department" class="su-select h-9 min-w-0 rounded-lg border border-[#d0d5dd] px-2 text-sm"><option value="">Any department</option>@foreach ($departments as $value)<option value="{{ $value }}">{{ $value }}</option>@endforeach</select>
                <select wire:model="ruleEmployment" aria-label="Employment type" class="su-select h-9 min-w-0 rounded-lg border border-[#d0d5dd] px-2 text-sm"><option value="">Any employment type</option>@foreach ($employment as $value)<option value="{{ $value }}">{{ $value }}</option>@endforeach</select>
                <input type="text" wire:model="ruleJobRole" maxlength="60" placeholder="Job role (any)" aria-label="Job role" class="h-9 min-w-0 rounded-lg border border-[#d0d5dd] px-3 text-sm">
                <select wire:model="ruleSite" aria-label="Site" class="su-select h-9 min-w-0 rounded-lg border border-[#d0d5dd] px-2 text-sm"><option value="">Any site</option>@foreach ($sites as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <input type="number" min="0" max="999" wire:model="ruleStarter" placeholder="Starter items" aria-label="Starter items" class="h-9 w-36 rounded-lg border border-[#d0d5dd] px-3 text-sm">
                <input type="number" min="0" max="999" wire:model="ruleReplacement" placeholder="Items each period" aria-label="Items each period" class="h-9 w-44 rounded-lg border border-[#d0d5dd] px-3 text-sm">
                <button type="submit" class="h-9 rounded-lg bg-[#242256] px-3.5 text-sm font-medium text-white">Add</button>
            </div>
            @foreach (['ruleGroup', 'ruleStarter', 'ruleReplacement'] as $field)@error($field)<span class="w-full text-xs text-[#b42318]">{{ $message }}</span>@enderror @endforeach
        </form>
    @endif
</div>
