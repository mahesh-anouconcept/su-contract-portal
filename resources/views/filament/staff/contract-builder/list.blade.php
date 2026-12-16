<x-contract-builder.shell :shell="$shell">
    @include('filament.staff.contract-builder._styles')
    <div class="cb-top"><h1>Contract builder</h1></div>
    <div class="cb-list" role="list">
        @forelse ($contracts as $contract)
            <a class="cb-row" role="listitem" href="{{ $contract['url'] }}" style="color:inherit;text-decoration:none">
                <span class="cb-tb" style="color:#666687;border-color:#dcdce4;background:#fff"><svg class="cb-i"><use href="#cb-component"/></svg></span>
                <div style="flex:1;min-width:0">
                    <div class="cb-nm" style="min-width:0">{{ $contract['name'] }}</div>
                    <div class="cb-ty" style="font-size:12px">{{ $contract['client'] ?? 'No client name yet' }} · {{ $contract['status'] }}</div>
                </div>
                <span class="cb-r"><svg class="cb-i"><use href="#cb-pencil"/></svg></span>
            </a>
        @empty
            <div class="cb-empty">No contracts yet</div>
        @endforelse
    </div>
</x-contract-builder.shell>
