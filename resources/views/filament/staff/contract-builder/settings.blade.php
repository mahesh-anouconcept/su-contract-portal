<x-contract-builder.shell :back="['url' => $backUrl, 'label' => 'Contracts']">
    @include('filament.staff.contract-builder._styles')
    <style>
        .cb-hub a{display:flex;gap:16px;align-items:center;padding:18px 22px;border-bottom:1px solid var(--line);color:inherit;text-decoration:none}
        .cb-hub a:last-child{border-bottom:0}
        .cb-hub a:hover{background:#fafaff}
        .cb-hub .ic{width:40px;height:40px;border-radius:8px;background:var(--pl);color:var(--p);display:grid;place-items:center;flex:none}
        .cb-hub .ic svg{width:20px;height:20px}
        .cb-hub .go{margin-left:auto;color:#a5a5ba}
    </style>
    <div class="cb-top"><h1>Contract settings</h1></div>
    <p class="cb-sub">Changes here affect every contract that uses them.</p>
    <div class="cb-list cb-hub" role="list" style="border-radius:8px;overflow:hidden">
        @foreach ($rows as $row)
            <a role="listitem" href="{{ $row['url'] }}">
                <span class="ic"><x-filament::icon :icon="$row['icon']" /></span>
                <span style="min-width:0">
                    <b style="display:flex;align-items:center;gap:8px">{{ $row['name'] }}@if ($row['soon'])<x-filament::badge color="gray" size="sm">Coming later</x-filament::badge>@endif</b>
                    <span style="color:var(--mute)">{{ $row['about'] }}</span>
                </span>
                <span class="go"><x-filament::icon icon="heroicon-m-chevron-right" style="width:20px;height:20px" /></span>
            </a>
        @endforeach
    </div>
</x-contract-builder.shell>
