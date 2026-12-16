<x-contract-builder.shell :back="['url' => $backUrl, 'label' => 'Field groups']">
    @include('filament.staff.contract-builder._styles')
    <div x-data="cbBuilder(@js(['mode' => 'library', 'entry' => $entry, 'types' => $types, 'canEdit' => $canEdit, 'componentNames' => $componentNames, 'sources' => $sources, 'stale' => $stale]))" wire:ignore
         @keydown.escape.window="tg.open = st.open = false" x-cloak>
        <div class="cb-stale" x-show="stale" role="alert"><span x-text="staleText"></span> <button type="button" class="cb-btn" @click="reload()">Reload</button></div>

        <template x-for="c in cards" :key="c.id">
            <div>
                <div class="cb-top">
                    <input type="text" class="cb-name-edit" x-model="c.nameEdit" :size="Math.max(8, (c.nameEdit || '').length)" maxlength="60" aria-label="Field group name"
                           :readonly="!c.renamable || !canEdit" @blur="finishName(c)" @keydown.enter.prevent="$el.blur()"
                           :title="c.renamable ? '' : 'A ready-made field group keeps its name'">
                    <svg class="cb-i" x-show="c.renamable && canEdit" style="color:var(--mute)" aria-hidden="true"><use href="#cb-pencil"/></svg>
                    <span class="cb-ty" x-text="'· ' + c.stage"></span>
                </div>
                <div class="cb-list" role="list">
                    <template x-for="(f, i) in c.fields" :key="f.id">
                        @include('filament.staff.contract-builder._rows', ['c' => 'c'])
                    </template>
                    <div class="cb-empty" x-show="!c.fields.length">No fields yet</div>
                    <button type="button" class="cb-add" :disabled="!canEdit" @click="openTypes(c)"><i><svg class="cb-i"><use href="#cb-plus"/></svg></i>Add another field to this field group</button>
                </div>
            </div>
        </template>

        @include('filament.staff.contract-builder.editor')
    </div>

    <h2 style="font-size:16px;font-weight:700;margin:28px 0 10px">Used in ({{ count($usedIn) }})</h2>
    @if ($usedIn === [])
        <div class="cb-list" style="padding:32px;text-align:center;color:var(--mute);border-radius:8px">No contract uses this field group yet.</div>
    @else
        <table class="cb-list" style="width:100%;border-collapse:collapse;table-layout:fixed;border-radius:8px;overflow:hidden">
            <colgroup><col><col style="width:160px"></colgroup>
            <thead><tr><th style="text-align:left;padding:10px 16px;font-size:11px;letter-spacing:.05em;text-transform:uppercase;color:var(--mute);background:#fafafc">Contract</th><th style="text-align:left;padding:10px 16px;font-size:11px;letter-spacing:.05em;text-transform:uppercase;color:var(--mute);background:#fafafc">Status</th></tr></thead>
            <tbody>
                @foreach ($usedIn as $contract)
                    <tr><td style="padding:12px 16px;border-top:1px solid #f0f0f5"><span class="cb-trunc" title="{{ $contract['name'] }}">{{ $contract['name'] }}</span></td><td style="padding:12px 16px;border-top:1px solid #f0f0f5"><x-filament::badge :color="match ($contract['status']) { 'Live' => 'success', 'Draft', 'Archived' => 'gray', 'Ended' => 'danger', default => 'warning' }">{{ $contract['status'] }}</x-filament::badge></td></tr>
                @endforeach
            </tbody>
        </table>
    @endif
    <h2 style="font-size:16px;font-weight:700;margin:28px 0 10px">History</h2>
    @if ($history === [])
        <div class="cb-list" style="padding:32px;text-align:center;color:var(--mute);border-radius:8px">No changes yet. This field group is as the system supplied it.</div>
    @else
        <table class="cb-list" style="width:100%;border-collapse:collapse;table-layout:fixed;border-radius:8px;overflow:hidden">
            <colgroup><col style="width:180px"><col style="width:200px"><col></colgroup>
            <thead><tr>@foreach (['When', 'Who', 'What changed'] as $heading)<th style="text-align:left;padding:10px 16px;font-size:11px;letter-spacing:.05em;text-transform:uppercase;color:var(--mute);background:#fafafc">{{ $heading }}</th>@endforeach</tr></thead>
            <tbody>
                @foreach ($history as $row)
                    <tr><td style="padding:12px 16px;border-top:1px solid #f0f0f5;color:var(--mute)">{{ $row['when'] }}</td><td style="padding:12px 16px;border-top:1px solid #f0f0f5">{{ $row['who'] }}</td><td style="padding:12px 16px;border-top:1px solid #f0f0f5">{{ $row['what'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif
</x-contract-builder.shell>
