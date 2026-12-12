{{-- Recent changes, Figma 18:625: who changed what and when, from the audit trail. Escaped output only. --}}
@php
    $recent = $getLivewire()->screen()->recent();
    $historyUrl = \App\Filament\Staff\Pages\StaffActivityLog::canAccess() ? \App\Filament\Staff\Pages\StaffActivityLog::getUrl() : null;
@endphp
<section class="flex flex-col gap-3 rounded-xl border border-[#e4e7ec] bg-white p-5" data-test="product-recent" aria-label="Recent changes">
    <div class="flex items-center gap-2">
        <h2 class="flex-1 text-[15px] font-semibold leading-[22px] tracking-[-0.1px] text-[#0e1726]">Recent changes</h2>
        @if ($historyUrl)<a href="{{ $historyUrl }}" class="text-[13px] font-medium leading-[18px] text-[#2451c2]">History</a>@endif
    </div>
    @forelse ($recent as $change)
        <div class="flex flex-col" data-test="recent-change">
            <span class="text-[13px] font-medium leading-[18px] text-[#0e1726]">{{ $change['who'] }}</span>
            <span class="text-xs font-medium leading-4 text-[#667085]">{{ $change['what'] }} · {{ $change['at'] }}</span>
        </div>
    @empty
        <p class="text-[13px] leading-[18px] text-[#667085]">No changes recorded yet.</p>
    @endforelse
</section>
