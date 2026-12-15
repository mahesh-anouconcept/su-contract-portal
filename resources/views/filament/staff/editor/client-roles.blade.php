{{-- Client roles, Figma B-05: the main admin and every role of the contract, with how many people hold it and what it may do. --}}
<div class="flex flex-col gap-3" data-test="client-roles">
    <table class="w-full text-left text-[13px] leading-[18px]">
        <thead><tr class="bg-[#f9fafb] text-xs font-medium text-[#667085]"><th class="px-3 py-2">Role</th><th class="px-3 py-2">From</th><th class="px-3 py-2">People</th><th class="px-3 py-2">May do</th></tr></thead>
        <tbody>
            <tr class="border-t border-[#eef0f3]"><td class="px-3 py-2.5 font-medium text-[#0e1726]">Main admin</td><td class="px-3 py-2.5 text-[#667085]">Built in</td><td class="px-3 py-2.5">{{ $mainAdmins }}</td><td class="px-3 py-2.5 text-[#475467]">Everything the access ceiling allows, for the whole contract</td></tr>
            @foreach ($roles as $role)
                <tr @class(['border-t border-[#eef0f3]', 'bg-[#fff8eb]' => $role['blocked']]) data-role="{{ $role['name'] }}">
                    <td class="px-3 py-2.5 font-medium text-[#0e1726]">{{ $role['name'] }}</td>
                    <td class="px-3 py-2.5 text-[#667085]">Role</td>
                    <td class="px-3 py-2.5">{{ $role['people'] }}</td>
                    <td class="px-3 py-2.5 text-[#475467]">{{ $role['can'] !== '' ? $role['can'] : 'Nothing yet' }}@if ($role['blocked']) <span class="ml-2 inline-flex items-center gap-1 text-xs font-medium text-[#a15c07]" data-test="role-blocked"><x-filament::icon icon="heroicon-m-lock-closed" class="size-3" />Blocked by the ceiling</span>@endif</td>
                </tr>
            @endforeach
        </tbody>
    </table>
    <p class="flex gap-2 rounded-lg bg-[#eef4ff] px-3 py-2.5 text-[13px] text-[#2451c2]"><x-filament::icon icon="heroicon-o-information-circle" class="mt-0.5 size-4 shrink-0" />The client’s main admin builds and changes roles, inside the access ceiling.</p>
</div>
