{{-- Accounts tree, Figma 14:468: tree rows 10 px radius with 20 px connectors, switches in the side panel (380 px). --}}
@php
    $card = 'rounded-xl border border-[#e4e7ec] bg-white dark:border-white/10 dark:bg-gray-900';
    $button = 'flex h-9 items-center justify-center gap-1.5 rounded-lg px-3.5 text-sm font-medium leading-5 shadow-[0_1px_1px_#1018280d]';
@endphp
<div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_380px]" data-test="hub-accounts">
    <div class="{{ $card }} pb-4">
        <div class="flex flex-wrap items-center gap-3 px-6 pb-3.5 pt-5">
            <div class="flex min-w-0 flex-1 flex-col gap-1">
                <h2 class="text-lg font-semibold leading-[26px] tracking-[-0.2px] text-[#0e1726] dark:text-white">Accounts</h2>
                <p class="text-[13px] leading-[18px] text-[#475467]">The head office and the branches under it. Use “Move to” to change who reports to whom. Each account’s switches decide how it works.</p>
            </div>
            @if ($canInvite)
                @if ($limits['users_full'])
                    <button type="button" disabled data-test="import-disabled" class="{{ $button }} cursor-not-allowed border border-[#e4e7ec] bg-[#f6f7f9] text-[#98a2b3]"><x-filament::icon icon="heroicon-m-arrow-up-tray" class="size-4" /> Import people</button>
                @else
                    <button type="button" wire:click="mountAction('importPeople')" class="{{ $button }} border border-[#d0d5dd] bg-white text-[#0e1726] hover:bg-[#f6f7f9]"><x-filament::icon icon="heroicon-m-arrow-up-tray" class="size-4" /> Import people</button>
                @endif
            @endif
            @if ($canAdd)
                @if ($limits['branches_full'])
                    <button type="button" disabled data-test="add-disabled" class="{{ $button }} cursor-not-allowed bg-[#98a2b3] text-white"><x-filament::icon icon="heroicon-m-plus" class="size-4" /> Add account</button>
                @else
                    <button type="button" wire:click="mountAction('addBranch')" class="{{ $button }} bg-[#242256] text-white hover:bg-[#302d73]"><x-filament::icon icon="heroicon-m-plus" class="size-4" /> Add account</button>
                @endif
            @endif
        </div>
        @if ($limits['users_full'] || $limits['branches_full'])
            <div class="mx-6 mb-3.5 flex items-center gap-2.5 rounded-lg border border-[#f5d9a8] bg-[#fff8eb] px-3.5 py-2.5" data-test="limit-reached">
                <x-filament::icon icon="heroicon-m-exclamation-triangle" class="size-4 shrink-0 text-[#a15c07]" />
                <span class="flex min-w-0 flex-1 flex-col">
                    <span class="text-[13px] font-medium leading-[18px] text-[#a15c07]">{{ $limits['users_full'] ? 'User limit reached · '.$limits['users'].' of '.$limits['max_users'].' users' : 'Branch limit reached · '.$limits['branches'].' of '.$limits['max_branches'].' branches' }}</span>
                    <span class="text-xs font-medium leading-4 text-[#a15c07]">This contract allows {{ $limits['users_full'] ? $limits['max_users'].' users' : $limits['max_branches'].' branches' }}. Raise the limit in the contract rules.</span>
                </span>
                @if ($limitsUrl)<a href="{{ $limitsUrl }}" class="shrink-0 text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline">Change limits</a>@endif
            </div>
        @endif
        @if ($limits['max_users'] !== null || $limits['max_branches'] !== null)
            <p class="px-6 pb-3 text-xs font-medium leading-4 text-[#667085]" data-test="limit-hint">{{ collect([$limits['max_users'] !== null ? $limits['users'].' of '.$limits['max_users'].' users' : null, $limits['max_branches'] !== null ? $limits['branches'].' of '.$limits['max_branches'].' branches' : null])->filter()->implode(' · ') }}</p>
        @endif
        <div class="flex flex-wrap gap-4 px-6 pb-3.5">
            <span class="flex items-center gap-1.5 text-xs font-medium leading-4 text-[#667085]"><span class="size-1.5 rounded-full bg-[#2e9e57]"></span>People on = branch or manager account</span>
            <span class="flex items-center gap-1.5 text-xs font-medium leading-4 text-[#667085]"><span class="size-1.5 rounded-full bg-[#98a2b3]"></span>People off = sub-agent (orders for itself)</span>
        </div>

        <ul class="flex flex-col gap-2 px-6">
            @foreach ($rows as $row)
                @php($account = $row['account'])
                @php($isSelected = $selected !== null && $selected->id === $account->id)
                <li class="flex items-center" style="padding-left: {{ $row['depth'] * 32 }}px" data-account="{{ $account->id }}">
                    @if ($row['depth'] > 0)<span class="h-px w-5 shrink-0 bg-[#d0d5dd]"></span>@endif
                    <div @class(['flex min-w-0 flex-1 flex-wrap items-center gap-2.5 rounded-[10px] bg-white py-2.5 pl-3 pr-3 dark:bg-gray-900', 'border border-[#e4e7ec]' => ! $isSelected, 'border-[1.5px] border-[#242256]' => $isSelected])>
                        <button type="button" wire:click="selectAccount({{ $account->id }})" class="flex min-w-0 flex-1 items-center gap-2.5 text-left">
                            <span @class(['flex size-8 shrink-0 items-center justify-center rounded-lg', 'bg-[#242256] text-white' => $account->parent_id === null, 'bg-[#eef0f3] text-[#475467]' => $account->parent_id !== null])>
                                <x-filament::icon :icon="$account->parent_id === null ? 'heroicon-o-squares-2x2' : ($account->is_sub_agent ? 'heroicon-o-user' : 'heroicon-o-building-storefront')" class="size-4" />
                            </span>
                            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                                <span class="truncate text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">{{ $account->name }}</span>
                                <span class="truncate text-xs font-medium leading-4 text-[#667085]">
                                    {{ $account->parent_id === null ? ($showAdmin && isset($mainAdmins[$account->id]) ? 'Main admin: '.$mainAdmins[$account->id] : 'Head office') : ($account->is_sub_agent ? 'Sub-agent · orders for itself' : 'Branch') }} · {{ $row['people'] }} {{ $row['people'] === 1 ? 'person' : 'people' }}
                                </span>
                            </span>
                        </button>
                        @if ($account->is_sub_agent)
                            <span class="flex h-[22px] items-center rounded-md bg-[#eef0f3] px-[7px] text-xs font-medium leading-4 text-[#344054]">People off</span>
                        @else
                            <span class="flex h-[22px] items-center gap-1 rounded-md bg-[#ecf8ef] px-[7px] text-xs font-medium leading-4 text-[#1f7a42]"><x-filament::icon icon="heroicon-m-users" class="size-3" />People on</span>
                        @endif
                        <span class="flex h-[22px] items-center gap-1 rounded-md bg-[#eef4ff] px-[7px] text-xs font-medium leading-4 text-[#2451c2]"><x-filament::icon icon="heroicon-m-map-pin" class="size-3" />{{ ! $account->hasAddress() ? 'No delivery address' : ($account->parent_id === null ? 'Delivers to head office' : ($account->is_sub_agent ? 'Delivers to own address' : 'Delivers to branch')) }}</span>
                        @include('filament.staff.setup.account-menu', ['account' => $account])
                    </div>
                </li>
            @endforeach
        </ul>
        @if ($canAdd)
            <button type="button" wire:click="mountAction('addBranch')" class="mt-3 flex items-center gap-2 px-6 pt-3 text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline"><x-filament::icon icon="heroicon-m-plus" class="size-3.5" />Add an account under head office</button>
        @endif
    </div>

    <div class="flex flex-col gap-4">
        @if ($showAdmin)
        <div class="{{ $card }} flex flex-col gap-3 p-5" data-test="hub-main-admin">
            @php($adminHeld = collect($held ?? [])->firstWhere('membership', $admin?->id))
            <div class="flex items-center gap-2">
                <h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726] dark:text-white">Main admin</h2>
                @if ($adminHeld)<span class="inline-flex items-center gap-1.5 rounded-full bg-[#eef4ff] py-0 pl-2 pr-[9px] text-xs font-medium leading-4 text-[#2451c2]"><span class="size-1.5 rounded-full bg-[#2451c2]"></span>Scheduled</span>@endif
            </div>
            <p class="text-xs font-medium leading-4 text-[#667085]">Runs the contract for the client. They invite their own people, within what the contract allows.</p>
            @if ($admin)
                <div class="flex items-center gap-2.5 rounded-[10px] border border-[#eef0f3] bg-[#fbfbfc] p-3">
                    <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-[#eeeef8] text-[13px] font-medium leading-[18px] text-[#302d73]">{{ collect(preg_split('/\s+/', trim((string) $admin->user?->name)) ?: [])->filter()->take(2)->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))->implode('') }}</span>
                    <span class="flex min-w-0 flex-1 flex-col">
                        <span class="text-[13px] font-medium leading-[18px] text-[#0e1726]">{{ $admin->user?->name }}</span>
                        <span class="truncate text-xs font-medium leading-4 text-[#667085]">{{ $admin->user?->email }}</span>
                    </span>
                    @if ($adminHeld && $canInvite)<button type="button" wire:click="cancelHeldInvitation({{ $admin->id }})" wire:confirm="Cancel the held invitation for {{ $admin->user?->name }}? You can then invite someone else as main admin." class="text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline">Change</button>@endif
                </div>
                @if ($adminHeld)<p class="text-xs font-medium leading-4 text-[#667085]">Invite email sends when you publish. The link lasts 30 days.</p>@endif
            @elseif ($canInvite)
                <button type="button" @disabled($limits['users_full']) @if (! $limits['users_full']) wire:click="mountAction('invitePeople')" @endif @class([$button, 'w-full border', 'border-[#d0d5dd] bg-white text-[#0e1726] hover:bg-[#f6f7f9]' => ! $limits['users_full'], 'cursor-not-allowed border-[#e4e7ec] bg-[#f6f7f9] text-[#98a2b3]' => $limits['users_full']])><x-filament::icon icon="heroicon-m-plus" class="size-4" /> Invite the main admin</button>
            @else
                <p class="text-[13px] leading-[18px] text-[#667085]">No main admin yet.</p>
            @endif
            @php($otherHeld = collect($held ?? [])->reject(fn ($one) => $one['membership'] === $admin?->id)->all())
            @if ($otherHeld !== [])
                <div class="flex flex-col gap-2" data-test="setup-held-people">
                    <span class="text-[11px] font-semibold uppercase leading-4 tracking-[0.6px] text-[#667085]">Invites held until you publish</span>
                    @foreach ($otherHeld as $one)
                        <div class="flex items-center gap-2">
                            <span class="min-w-0 flex-1 truncate text-[13px] leading-[18px] text-[#0e1726] dark:text-white">{{ $one['name'] }} <span class="text-[#667085]">· {{ $one['role'] }}</span></span>
                            <span class="rounded-md bg-[#fff7e6] px-[7px] py-0.5 text-xs font-medium text-[#a15c07]">Invite held until you publish</span>
                            @if ($canInvite)<button type="button" wire:click="cancelHeldInvitation({{ $one['membership'] }})" class="text-xs font-medium text-[#2451c2] hover:underline">Cancel</button>@endif
                        </div>
                    @endforeach
                    <p class="text-xs font-medium leading-4 text-[#667085]">No email is sent until the contract is published. Then each person gets one invitation.</p>
                </div>
            @endif
        </div>
        @endif

        @if ($selected)
            <div class="{{ $card }} flex flex-col" data-test="hub-selected">
                <div class="flex items-center gap-2 px-5 pb-1 pt-[18px]">
                    <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span class="text-[11px] font-semibold leading-4 tracking-[0.6px] text-[#667085]">SELECTED ACCOUNT</span>
                        <span class="truncate text-lg font-semibold leading-[26px] tracking-[-0.2px] text-[#0e1726] dark:text-white">{{ $selected->name }}</span>
                    </div>
                    @include('filament.staff.setup.account-menu', ['account' => $selected])
                </div>
                <div class="flex items-center gap-3 border-b border-[#eef0f3] px-5 py-3">
                    <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                        <span class="text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">People can sign in under this account</span>
                        <span class="text-xs font-medium leading-4 text-[#667085]">On: it is a branch with its own staff. Off: it becomes a sub-agent.</span>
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
                <div class="flex flex-col gap-1.5 px-5 py-3">
                    <span class="text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">Delivery address</span>
                    <span class="flex min-h-9 items-center gap-2 rounded-lg border border-[#d0d5dd] bg-white px-3 text-sm leading-5 text-[#0e1726]">
                        <span class="min-w-0 flex-1 truncate">{{ $selected->hasAddress() ? collect([$selected->address_line_one, $selected->address_suburb, $selected->address_state?->value, $selected->address_postcode])->filter()->implode(', ') : 'No address yet' }}</span>
                        <x-filament::icon icon="heroicon-m-chevron-up-down" class="size-4 shrink-0 text-[#667085]" />
                    </span>
                    @if ($addressUrl)<a href="{{ $addressUrl }}" class="text-xs font-medium leading-4 text-[#2451c2] hover:underline">Edit addresses</a>@endif
                </div>
                @if ($canInvite && ! $selected->is_sub_agent)
                    <div class="flex flex-col gap-2 px-5 pb-5 pt-2" data-test="selected-invite">
                        <span class="text-[13px] font-medium leading-[18px] text-[#0e1726] dark:text-white">People</span>
                        <button type="button" @disabled($limits['users_full']) @if (! $limits['users_full']) wire:click="mountAction('invitePeople', { account: {{ $selected->id }} })" @endif data-test="invite-button" @class([$button, 'w-full border', 'border-[#d0d5dd] bg-white text-[#0e1726] hover:bg-[#f6f7f9]' => ! $limits['users_full'], 'cursor-not-allowed border-[#e4e7ec] bg-[#f6f7f9] text-[#98a2b3]' => $limits['users_full']])><x-filament::icon icon="heroicon-m-envelope" class="size-4" /> Invite people</button>
                        @if ($managersOnly ?? false)
                            <button type="button" wire:click="mountAction('addWithoutLogin', { account: {{ $selected->id }} })" data-test="add-without-login" title="Only managers sign in to this contract. Staff are added without a sign-in, and their manager orders for them." class="{{ $button }} w-full border border-[#d0d5dd] bg-white text-[#0e1726] hover:bg-[#f6f7f9]"><x-filament::icon icon="heroicon-m-user-plus" class="size-4" /> Add a person without a sign-in</button>
                        @endif
                        @if ($limits['users_full'])<p class="text-xs font-medium leading-4 text-[#b42323]" data-test="invite-paused">Invites are paused. The contract is at its {{ $limits['max_users'] }} user limit.</p>@endif
                        <span class="text-xs font-medium leading-4 text-[#667085]">{{ ($invitesHeld ?? false) ? 'They get a sign-in link when you publish. You can do this later.' : 'They get a sign-in link by email straight away.' }}</span>
                    </div>
                @endif
            </div>
        @endif
    </div>
</div>
