<x-contract-builder.shell :back="$backUrl ? ['url' => $backUrl, 'label' => 'Contracts'] : null">
    @include('filament.staff.contract-builder._styles')
    <div class="cb-top"><h1>Templates</h1><x-filament::badge color="gray">Coming later</x-filament::badge></div>
    <p class="cb-sub">The starting point for a Guided contract: field groups, default values and required fields.</p>
    <div class="cb-list" style="padding:56px 24px;text-align:center;color:var(--mute);border-radius:8px">
        <x-filament::icon icon="heroicon-o-rectangle-group" style="width:36px;height:36px;margin:0 auto 10px;color:#a5a5ba" />
        <div style="font-weight:600;color:var(--ink)">Templates arrive with Guided start</div>
        <div>Until then, build each contract yourself with New contract › Custom.</div>
    </div>
</x-contract-builder.shell>
