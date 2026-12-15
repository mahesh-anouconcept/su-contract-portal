{{-- Invite or import people, Figma B-06: the held banner, the latest people, and one inline row to add a person. Shared by the editor and the contract's People tab. --}}
<div class="flex flex-col gap-3" data-test="people-invite" x-data="{ adding: false }" x-on:open-add-person.window="adding = true; $nextTick(() => $refs.personName?.focus())">
    @if ($invitesHeld)
        <p class="flex items-center gap-2 rounded-lg bg-[#eef4ff] px-3.5 py-2.5 text-[13px] leading-[18px] text-[#2451c2]" data-test="invites-held"><x-filament::icon icon="heroicon-o-clock" class="size-4 shrink-0" />Held until the first publish: {{ number_format($heldCount) }} {{ $heldCount === 1 ? 'invite is' : 'invites are' }} ready and none have been sent. Nobody can sign in yet.</p>
    @endif
    @if ($showList ?? true)
        @if ($seePeople)
            <div class="overflow-hidden rounded-lg border border-[#e4e7ec]">
                <table class="w-full text-left text-[13px] leading-[18px]" data-test="people-rows">
                    <thead><tr class="bg-[#f9fafb] text-xs font-medium text-[#667085]"><th class="px-3 py-2">Name</th><th class="px-3 py-2">Account</th><th class="px-3 py-2">Department</th><th class="px-3 py-2">Employment</th><th class="px-3 py-2">Role</th><th class="px-3 py-2">Invite</th></tr></thead>
                    <tbody>
                        @forelse ($rows as $row)
                            <tr class="border-t border-[#eef0f3]">
                                <td class="px-3 py-2.5 font-medium text-[#0e1726]">{{ $row['name'] }}</td>
                                <td class="px-3 py-2.5 text-[#475467]">{{ $row['account'] }}</td>
                                <td class="px-3 py-2.5 text-[#475467]">{{ $row['department'] ?: '—' }}</td>
                                <td class="px-3 py-2.5 text-[#475467]">{{ $row['employment'] ?: '—' }}</td>
                                <td class="px-3 py-2.5 text-[#475467]">{{ $row['role'] }}</td>
                                <td class="px-3 py-2.5"><span class="inline-flex rounded-full bg-[#eef0f3] px-2 py-0.5 text-xs font-medium text-[#344054]">{{ $row['invite'] }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-3 py-4 text-[#667085]">Nobody here yet. Add the main admin, or import a list of people.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="text-[13px] leading-[18px] text-[#2451c2]">Showing {{ count($rows) }} of {{ number_format($total) }}@if ($directoryUrl) · <a href="{{ $directoryUrl }}" class="hover:underline">Open the full people list</a>@endif</p>
        @else
            <p class="rounded-lg bg-[#f6f7f9] px-3.5 py-2.5 text-[13px] text-[#667085]">Names and emails need the People directory permission.</p>
        @endif
    @endif
    @if ($canInvite)
        <button type="button" x-show="! adding" x-on:click="adding = true; $nextTick(() => $refs.personName.focus())" class="flex items-center gap-2 self-start text-[13px] font-medium leading-[18px] text-[#2451c2] hover:underline" data-test="add-person-link"><x-filament::icon icon="heroicon-m-plus" class="size-3.5" />Add a person</button>
        <form x-show="adding" x-cloak wire:submit="addPersonInline" x-on:keydown.escape="adding = false" class="flex flex-wrap items-start gap-2" data-test="add-person-row">
            <div class="flex min-w-40 flex-1 flex-col gap-1"><input type="text" x-ref="personName" wire:model="newPersonName" maxlength="255" placeholder="Name" aria-label="Their name" class="h-9 rounded-lg border border-[#d0d5dd] px-3 text-sm">@error('newPersonName')<span class="text-xs text-[#b42318]">{{ $message }}</span>@enderror</div>
            <div class="flex min-w-48 flex-1 flex-col gap-1"><input type="email" wire:model="newPersonEmail" maxlength="255" placeholder="Email, then Enter" aria-label="Their email" class="h-9 rounded-lg border border-[#d0d5dd] px-3 text-sm">@error('newPersonEmail')<span class="text-xs text-[#b42318]">{{ $message }}</span>@enderror</div>
            <div class="flex flex-col gap-1"><select wire:model="newPersonAccount" aria-label="Their account" class="h-9 rounded-lg border border-[#d0d5dd] px-2 text-sm"><option value="">Account</option>@foreach ($accounts as $id => $path)<option value="{{ $id }}">{{ $path }}</option>@endforeach</select>@error('newPersonAccount')<span class="text-xs text-[#b42318]">{{ $message }}</span>@enderror</div>
            <div class="flex flex-col gap-1"><select wire:model="newPersonRole" aria-label="Their role" class="h-9 rounded-lg border border-[#d0d5dd] px-2 text-sm"><option value="">Role</option>@foreach ($roles as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select>@error('newPersonRole')<span class="text-xs text-[#b42318]">{{ $message }}</span>@enderror</div>
            <button type="submit" class="h-9 rounded-lg bg-[#242256] px-3.5 text-sm font-medium text-white">Add</button>
        </form>
    @endif
</div>
