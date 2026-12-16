{{-- The accounts tree, Figma B-04: one component for the editor's Accounts group and the People tab's Accounts page. Rows and
     the selected account's switches; add, rename, move and deactivate happen in the row (no pop-ups). Text is escaped. --}}
@php
    $button = 'flex h-9 items-center justify-center gap-1.5 rounded-lg px-3.5 text-sm font-medium leading-5';
@endphp
<div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_360px]" data-test="accounts-tree" x-data="{ adding: false, collapsed: [] }" x-on:open-add-account.window="adding = true; $nextTick(() => $refs.addName?.focus())">
    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap gap-2">
            <span class="inline-flex items-center gap-1.5 rounded-md bg-[#ecf8ef] px-2 py-1 text-xs font-medium text-[#1f7a42]"><x-filament::icon icon="heroicon-m-users" class="size-3" />People on = branch or manager account</span>
            <span class="inline-flex items-center gap-1.5 rounded-md bg-[#eef0f3] px-2 py-1 text-xs font-medium text-[#344054]"><x-filament::icon icon="heroicon-m-user" class="size-3" />People off = sub-agent, orders for itself</span>
        </div>

        @if ($limits['users_full'] || $limits['branches_full'])
            <p class="flex items-center gap-2 rounded-lg border border-[#f5d9a8] bg-[#fff8eb] px-3.5 py-2.5 text-[13px] font-medium text-[#a15c07]" data-test="limit-reached">
                <x-filament::icon icon="heroicon-m-exclamation-triangle" class="size-4 shrink-0" />{{ $limits['users_full'] ? 'User limit reached · '.$limits['users'].' of '.$limits['max_users'].' users' : 'Branch limit reached · '.$limits['branches'].' of '.$limits['max_branches'].' branches' }}
            </p>
        @endif

        @php($stack = [])
        <ul class="flex flex-col gap-2">
            @foreach ($rows as $index => $row)
                @php($account = $row['account'])
                @php($stack = array_slice($stack, 0, $row['depth']))
                @php($ancestors = $stack)
                @php($stack[] = $account->id)
                @php($hasChildren = isset($rows[$index + 1]) && $rows[$index + 1]['depth'] > $row['depth'])
                @php($isSelected = $selected !== null && $selected->id === $account->id)
                <li class="flex items-center" style="padding-left: {{ $row['depth'] * 24 }}px" data-account="{{ $account->id }}" x-data="{ renaming: false, moving: false, ancestors: @js($ancestors) }" x-show="! ancestors.some((id) => collapsed.includes(id))">
                    <div @class(['flex min-w-0 flex-1 flex-wrap items-center gap-2.5 rounded-[10px] bg-white px-3 py-2.5 dark:bg-gray-900', 'border border-[#e4e7ec]' => ! $isSelected, 'border-2 border-[#242256]' => $isSelected])>
                        <span class="shrink-0 cursor-not-allowed text-[#d0d5dd]" aria-hidden="true" data-test="drag-handle-placeholder"><x-filament::icon icon="heroicon-m-bars-2" class="size-4" /></span>
                        @if ($hasChildren)
                            <button type="button" class="flex size-5 shrink-0 items-center justify-center text-[#667085]" aria-label="Show or hide the accounts under {{ $account->name }}" data-chevron="{{ $account->id }}" x-on:click="collapsed.includes({{ $account->id }}) ? collapsed = collapsed.filter((id) => id !== {{ $account->id }}) : collapsed.push({{ $account->id }})">
                                <x-filament::icon icon="heroicon-m-chevron-down" class="size-4 transition" x-bind:class="collapsed.includes({{ $account->id }}) && '-rotate-90'" />
                            </button>
                        @else
                            <span class="size-5 shrink-0"></span>
                        @endif
                        <button type="button" wire:click="selectAccount({{ $account->id }})" class="flex min-w-0 flex-1 items-center gap-2.5 text-left" x-show="! renaming && ! moving">
                            <span @class(['flex size-8 shrink-0 items-center justify-center rounded-lg', 'bg-[#242256] text-white' => $account->parent_id === null, 'bg-[#eef0f3] text-[#475467]' => $account->parent_id !== null])>
                                <x-filament::icon :icon="$account->parent_id === null ? 'heroicon-o-squares-2x2' : ($account->is_sub_agent ? 'heroicon-o-user' : 'heroicon-o-building-storefront')" class="size-4" />
                            </span>
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span class="truncate text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">{{ $account->name }}</span>
                                <span class="truncate text-xs leading-4 text-[#667085]">{{ $account->parent_id === null ? ($showAdmin && isset($mainAdmins[$account->id]) ? 'Main admin: '.$mainAdmins[$account->id] : ($levelNames[0] ?? 'Head office')) : ($account->is_sub_agent ? 'Sub-agent · orders for itself' : ($levelNames[$row['depth']] ?? 'Branch')) }} · {{ $row['people'] }} {{ $row['people'] === 1 ? 'person' : 'people' }}</span>
                            </span>
                        </button>
                        <form x-show="renaming" x-cloak x-data="{ blank: false }" class="flex w-full min-w-0 flex-1 flex-wrap items-center gap-2" x-on:submit.prevent="if (! $refs.name.value.trim()) { blank = true; return } blank = false; $wire.renameAccountInline({{ $account->id }}, $refs.name.value); renaming = false">
                            <input type="text" x-ref="name" value="{{ $account->name }}" maxlength="100" class="h-8 w-full min-w-[12rem] flex-1 basis-2/3 rounded-lg border px-2.5 text-sm" x-bind:class="blank ? 'border-[#d92d20]' : 'border-[#d0d5dd]'" aria-label="Account name">
                            <span x-show="blank" x-cloak class="w-full text-xs text-[#b42318]" data-test="rename-error">Type a name for the account.</span>
                            <button type="submit" class="text-[13px] font-medium text-[#2451c2]">Save</button>
                            <button type="button" class="text-[13px] font-medium text-[#667085]" x-on:click="renaming = false">Cancel</button>
                        </form>
                        @if ($account->parent_id !== null)
                            <div x-show="moving" x-cloak class="flex min-w-0 flex-1 items-center gap-2">
                                <select class="su-select h-8 min-w-0 flex-1 rounded-lg border border-[#d0d5dd] px-2 text-sm" aria-label="Move {{ $account->name }} under" x-on:change="$wire.moveAccountInline({{ $account->id }}, $event.target.value); moving = false">
                                    <option value="">Move under…</option>
                                    @foreach (app(\App\ContractEngine\AccountTree::class)->moveTargets($account->id) as $targetId => $path)
                                        <option value="{{ $targetId }}">{{ $path }}</option>
                                    @endforeach
                                </select>
                                <button type="button" class="text-[13px] font-medium text-[#667085]" x-on:click="moving = false">Cancel</button>
                            </div>
                        @endif
                        @if ($account->is_sub_agent)
                            <span class="flex h-[22px] items-center rounded-md bg-[#eef0f3] px-[7px] text-xs font-medium text-[#344054]">People off</span>
                        @else
                            <span class="flex h-[22px] items-center gap-1 rounded-md bg-[#ecf8ef] px-[7px] text-xs font-medium text-[#1f7a42]"><x-filament::icon icon="heroicon-m-users" class="size-3" />People on</span>
                        @endif
                        @if ($canEdit)
                            <x-filament::dropdown placement="bottom-end">
                                <x-slot name="trigger"><button type="button" class="flex size-6 items-center justify-center rounded-md text-[#667085] hover:bg-[#eef0f3]" aria-label="More for {{ $account->name }}"><x-filament::icon icon="heroicon-m-ellipsis-horizontal" class="size-4" /></button></x-slot>
                                <x-filament::dropdown.list>
                                    <x-filament::dropdown.list.item icon="heroicon-m-pencil-square" x-on:click="renaming = true; moving = false">Rename</x-filament::dropdown.list.item>
                                    @if ($account->parent_id !== null)
                                        <x-filament::dropdown.list.item icon="heroicon-m-arrows-pointing-out" x-on:click="moving = true; renaming = false">Move to</x-filament::dropdown.list.item>
                                        <x-filament::dropdown.list.item icon="heroicon-m-archive-box" color="danger" wire:click="deactivateAccountInline({{ $account->id }})" wire:confirm="Deactivate {{ $account->name }}? It must have no branches or people under it. It can be restored from the recycle bin.">Deactivate</x-filament::dropdown.list.item>
                                    @endif
                                </x-filament::dropdown.list>
                            </x-filament::dropdown>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>

        @if ($canAdd)
            <button type="button" x-show="! adding" x-on:click="adding = true; $nextTick(() => $refs.addName.focus())" class="flex items-center gap-2 text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline" data-test="add-account-link"><x-filament::icon icon="heroicon-m-plus" class="size-3.5" />Add an account under {{ mb_strtolower($rows[0]['account']->name ?? 'head office') }}</button>
            <form x-show="adding" x-cloak class="flex flex-wrap items-center gap-2" wire:submit="addAccountInline" x-on:keydown.escape="adding = false" data-test="add-account-row">
                <x-filament::icon icon="heroicon-m-plus" class="size-4 text-[#2451c2]" />
                <input type="text" x-ref="addName" wire:model="newAccountName" maxlength="100" placeholder="Account name, then Enter" aria-label="New account name" class="h-9 w-full min-w-[14rem] flex-1 basis-1/2 rounded-lg border px-3 text-sm {{ $errors->has('newAccountName') ? 'border-[#d92d20]' : 'border-[#d0d5dd]' }}" @disabled($limits['branches_full'])>
                <select wire:model="newAccountParent" aria-label="Add under" class="su-select h-9 rounded-lg border border-[#d0d5dd] px-2 text-sm">
                    @foreach (app(\App\ContractEngine\AccountTree::class)->addTargets() as $id => $path)
                        <option value="{{ $id }}">{{ $path }}</option>
                    @endforeach
                </select>
                @error('newAccountName')<span class="w-full text-xs text-[#b42318]" data-test="add-account-error">{{ $message }}</span>@enderror
            </form>
        @endif

        @if ($limits['max_users'] !== null || $limits['max_branches'] !== null)
            <p class="text-xs leading-4 text-[#667085]" data-test="limit-hint">{{ collect([$limits['max_branches'] !== null ? $limits['branches'].' of '.$limits['max_branches'].' branches' : null, $limits['max_users'] !== null ? $limits['users'].' of '.$limits['max_users'].' users' : null])->filter()->implode(' · ') }}. Limits come from Levels and limits.</p>
        @endif
    </div>

    @if ($selected)
        <div class="flex flex-col gap-3 rounded-xl bg-[#f9fafb] p-4" data-test="selected-account">
            <span class="text-[11px] font-semibold uppercase leading-4 tracking-[0.6px] text-[#667085]">Selected account</span>
            <div class="flex items-center gap-2">
                <span class="truncate text-lg font-semibold text-[#0e1726]">{{ $selected->name }}</span>
                <span class="inline-flex items-center gap-1 rounded-md bg-[#eef0f3] px-2 py-0.5 text-xs font-medium text-[#475467]"><x-filament::icon icon="heroicon-m-users" class="size-3" />{{ $selectedPeople }} {{ $selectedPeople === 1 ? 'person' : 'people' }}</span>
            </div>
            <div class="flex items-center gap-3">
                <span class="flex min-w-0 flex-1 flex-col">
                    <span class="text-[13px] font-medium text-[#0e1726]">People under this account</span>
                    <span class="text-xs leading-4 text-[#667085]">On: a branch with its own people. Off: a sub-agent with one login.</span>
                </span>
                @if ($selected->parent_id !== null && $canEdit)
                    <button type="button" role="switch" aria-checked="{{ $selected->is_sub_agent ? 'false' : 'true' }}" data-switch="{{ $selected->id }}"
                        wire:click="setSignIn({{ $selected->id }}, {{ $selected->is_sub_agent ? 'true' : 'false' }})"
                        @class(['relative h-5 w-[34px] shrink-0 rounded-full transition', 'bg-[#242256]' => ! $selected->is_sub_agent, 'bg-[#d0d5dd]' => $selected->is_sub_agent])>
                        <span @class(['absolute top-0.5 size-4 rounded-full bg-white shadow transition-all', 'left-[16px]' => ! $selected->is_sub_agent, 'left-0.5' => $selected->is_sub_agent])></span>
                    </button>
                @else
                    <span class="text-xs font-medium text-[#667085]">{{ $selected->parent_id === null ? 'Always on' : 'On' }}</span>
                @endif
            </div>
            <div class="flex flex-col gap-1.5">
                <span class="text-[13px] font-medium text-[#0e1726]">Delivery address</span>
                <span class="flex min-h-9 items-center rounded-lg border border-[#d0d5dd] bg-white px-3 text-sm text-[#0e1726]">{{ $selected->hasAddress() ? collect([$selected->address_line_one, $selected->address_suburb, $selected->address_state?->value, $selected->address_postcode])->filter()->implode(', ') : 'No address yet' }}</span>
                @if ($addressUrl)<a href="{{ $addressUrl }}" class="text-xs font-medium text-[#2451c2] hover:underline">Edit addresses</a>@endif
            </div>
            <div class="flex flex-col gap-1.5" data-test="placeholder-manager-login">
                <span class="flex items-center gap-2 text-[13px] font-medium text-[#0e1726]">Manager login (optional) <x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">Coming later</x-filament::badge></span>
                <input type="text" disabled aria-disabled="true" placeholder="Name or email of the manager" class="h-9 cursor-not-allowed rounded-lg border border-[#e4e7ec] bg-[#f6f7f9] px-3 text-sm text-[#98a2b3]">
            </div>
            <div class="flex items-center gap-3" data-test="placeholder-manager-approves">
                <span class="flex min-w-0 flex-1 flex-col"><span class="flex items-center gap-2 text-[13px] font-medium text-[#0e1726]">Manager approves orders <x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">Coming later</x-filament::badge></span><span class="text-xs leading-4 text-[#667085]">Orders from this account wait for the manager's yes.</span></span>
                <button type="button" role="switch" aria-checked="false" disabled class="relative h-5 w-[34px] shrink-0 cursor-not-allowed rounded-full bg-[#e4e7ec]"><span class="absolute left-0.5 top-0.5 size-4 rounded-full bg-white shadow"></span></button>
            </div>
            @if ($canInvite && ! $selected->is_sub_agent)
                <button type="button" @disabled($limits['users_full']) @if (! $limits['users_full']) wire:click="mountAction('invitePeople', { account: {{ $selected->id }} })" @endif class="{{ $button }} border border-[#d0d5dd] bg-white text-[#0e1726] disabled:text-[#98a2b3]" data-test="invite-button"><x-filament::icon icon="heroicon-m-user-plus" class="size-4" />Invite a person here</button>
            @endif
            <button type="button" disabled aria-disabled="true" class="{{ $button }} cursor-not-allowed border border-[#e4e7ec] bg-[#f6f7f9] text-[#98a2b3]" data-test="placeholder-move-everyone">Move everyone to… <x-filament::badge color="gray" icon="heroicon-m-lock-closed" size="sm">Coming later</x-filament::badge></button>
            <p class="text-xs leading-4 text-[#667085]">Every change here is audited and applies now.</p>
        </div>
    @endif
</div>
