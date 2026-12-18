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

        {{-- One one-time code for each change to the library's structure --}}
        <div class="cb-modal" style="z-index:90" x-show="cd.open" x-cloak @click.self="endCode(null)">
            <form class="cb-box" style="width:420px" role="dialog" aria-modal="true" aria-label="Code from your authenticator app" @submit.prevent="endCode(cd.code)">
                <div class="cb-bh"><span>Confirm this change</span><button type="button" class="cb-btn x" @click="endCode(null)" aria-label="Close"><svg class="cb-i"><use href="#cb-close"/></svg></button></div>
                <div class="cb-bb">
                    <label class="l" for="cb-cd-code">Code from your authenticator app</label>
                    <input type="text" id="cb-cd-code" x-ref="cdCode" x-model="cd.code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" style="max-width:200px;letter-spacing:.2em;text-align:center">
                </div>
                <div class="cb-bf"><button type="button" class="cb-btn" @click="endCode(null)">Cancel</button><button type="submit" class="cb-btn s">Confirm</button></div>
            </form>
        </div>
    </div>

    <table class="cb-list" role="group" aria-label="Field group settings" style="width:100%;border-collapse:collapse;margin-top:16px;border-radius:8px;overflow:hidden">
        <thead><tr>
            @foreach ([['Created by', null], ['Locked', 'Every field group is locked. Each change to it asks for a fresh code from your authenticator app, for that change only.'], ['Enabled', 'A disabled field group is not offered to any contract. A contract that already has it keeps it.'], ['Required', 'A required field group must be in every contract. Switch it off only where the portal has a safe default without it.']] as [$heading, $tip])
                <th style="text-align:{{ $tip === null ? 'left' : 'center' }};padding:10px 16px;font-size:11px;letter-spacing:.05em;text-transform:uppercase;color:var(--mute);background:#fafafc">{{ $heading }}@if ($tip) <span title="{{ $tip }}" tabindex="0" role="img" aria-label="{{ $tip }}" style="display:inline-flex;vertical-align:middle;margin-left:4px"><x-filament::icon icon="heroicon-o-information-circle" style="width:16px;height:16px" /></span>@endif</th>
            @endforeach
        </tr></thead>
        <tbody><tr>
            <td style="padding:12px 16px;border-top:1px solid #f0f0f5">{{ $controls['builtIn'] ? 'Built in' : ($controls['createdBy'] ?? 'Created') }}{{ $controls['createdOn'] ? ' on '.$controls['createdOn'] : '' }}</td>
            <td style="padding:12px 16px;border-top:1px solid #f0f0f5;text-align:center"><span role="img" aria-label="Locked" title="Locked{{ $controls['lockedBy'] ? ' by '.$controls['lockedBy'] : '' }}. Each change asks for a fresh one-time code." style="color:var(--p);display:inline-flex"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="5" y="11" width="14" height="10" rx="2"></rect><path d="M8 11V7a4 4 0 0 1 8 0v4"></path></svg></span></td>
            <td style="padding:12px 16px;border-top:1px solid #f0f0f5;text-align:center">
                <button type="button" class="cb-ibtn" @disabled(! $controls['can']) aria-pressed="{{ $controls['disabled'] ? 'false' : 'true' }}" aria-label="{{ $controls['disabled'] ? 'Enable this field group' : 'Disable this field group' }}" title="{{ $controls['disabled'] ? 'Disabled. Press to enable.' : 'Enabled. Press to disable.' }}" style="{{ $controls['disabled'] ? '' : 'color:var(--p)' }}" wire:click="mountAction('controlGroup', {control: 'disable', on: {{ $controls['disabled'] ? 'false' : 'true' }}})"><x-filament::icon icon="heroicon-o-check-circle" style="width:18px;height:18px" /></button>
            </td>
            <td style="padding:12px 16px;border-top:1px solid #f0f0f5;text-align:center">
                @if ($controls['required'] !== null)
                    <button type="button" class="cb-ibtn" @disabled(! $controls['can'] || (bool) $controls['requiredWhy']) aria-pressed="{{ $controls['required'] ? 'true' : 'false' }}" aria-label="{{ $controls['required'] ? 'Make this field group optional' : 'Make this field group required' }}" title="{{ $controls['requiredWhy'] ?: ($controls['required'] ? 'Required. Press to make optional.' : 'Optional. Press to make required.') }}" style="{{ $controls['required'] ? 'color:var(--p)' : '' }}" wire:click="mountAction('controlGroup', {control: 'required', on: {{ $controls['required'] ? 'false' : 'true' }}})"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 4v16M5 8l14 8M19 8L5 16"/></svg></button>
                @else
                    <span style="color:var(--mute)">–</span>
                @endif
            </td>
        </tr></tbody>
    </table>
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
