{{-- Account and campus addresses, Figma B-10: each account, its delivery address and who it serves. Read only here. --}}
<div class="overflow-hidden rounded-lg border border-[#e4e7ec]" data-test="delivery-addresses">
    <table class="w-full text-left text-[13px] leading-[18px]">
        <thead><tr class="bg-[#f9fafb] text-xs font-medium text-[#667085]"><th class="px-3 py-2">Account</th><th class="px-3 py-2">Delivery address</th><th class="px-3 py-2">Used for</th></tr></thead>
        <tbody>
            @forelse ($rows as $row)
                <tr class="border-t border-[#eef0f3]"><td class="px-3 py-2.5 font-medium text-[#0e1726]">{{ $row['account'] }}</td><td class="px-3 py-2.5 text-[#475467]">{{ $row['address'] }}</td><td class="px-3 py-2.5 text-[#475467]">{{ $row['used'] }}</td></tr>
            @empty
                <tr><td colspan="3" class="px-3 py-4 text-[#667085]">No accounts to show.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
