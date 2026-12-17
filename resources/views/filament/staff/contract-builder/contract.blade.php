<x-contract-builder.shell :back="['url' => $backUrl, 'label' => 'Contracts']">
    @include('filament.staff.contract-builder._styles')
    <style>
        .cb-bar{display:flex;align-items:center;gap:16px;background:#fff;border:1px solid var(--line);border-radius:10px;padding:12px 16px;margin-bottom:16px}
        .cb-bar-t{display:flex;flex-wrap:wrap;align-items:center;gap:6px 12px;flex:1;color:var(--mute)}
        .cb-bar-t b{color:var(--ink)}
        .cb-req{background:#fffbeb;border:1px solid #fde68a;color:#78350f;border-radius:8px;padding:12px 16px;margin:0 0 16px}
        .cb-req ul{margin:6px 0 0;padding-left:20px;list-style:disc;display:grid;gap:4px}
        .cb-soon{background:#fff;border:1px dashed #c0c0cf;border-radius:8px;padding:56px 24px;text-align:center;color:var(--mute)}
        .cb-soon b{display:block;color:var(--ink);font-size:16px;margin-bottom:4px}
        .cb-tbl{width:100%;border-collapse:collapse;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 1px 4px rgba(33,33,52,.1);table-layout:fixed}
        .cb-tbl th{text-align:left;font-size:11px;letter-spacing:.05em;text-transform:uppercase;color:var(--mute);padding:10px 16px;border-bottom:1px solid var(--line);background:#fafafc}
        .cb-tbl td{padding:12px 16px;border-bottom:1px solid #f0f0f5}
        .cb-pill{font-size:12px;border:1px solid #d1d5db;border-radius:6px;padding:2px 8px;color:#111827;background:#fff}
        .cb-tabbar{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:6px;margin-bottom:20px}
        .cb-tabs-row{display:flex;gap:4px;flex-wrap:wrap}
        .cb-tab{background:none;border:0;border-radius:8px;padding:8px 14px;font-size:14px;color:#374151;text-decoration:none}
        .cb-tab:hover{background:#f9fafb}
        .cb-tab.on{background:#f3f4f6;font-weight:600;color:#111827}
        .cb-golive{display:inline-block;text-decoration:none;background:#262056;color:#fff;border:0;border-radius:8px;padding:9px 16px;font-size:14px;font-weight:600;cursor:pointer}
        .cb-golive:hover{background:#1a1540}
        .fi-sc.fi-sc-has-gap:has(> .fi-grid-col > .fi-sc-component > .cb),.cb-frame > .fi-sc.fi-sc-has-gap{row-gap:0}
        .cb-fill{font-size:13px;font-weight:600;color:var(--p);text-decoration:none;margin-right:6px;white-space:nowrap}
        .cb-fill:hover{text-decoration:underline}
    </style>

    <div x-data="{open: false, name: @js($contractName), error: '', busy: false,
            async save() { this.busy = true; this.error = ''; const r = await $wire.renameContract(this.name); this.busy = false; if (r.ok) { window.location.reload(); } else { this.error = r.message; } }}"
         @keydown.escape.window="open = false">
        <div class="cb-top" style="margin-bottom:14px;gap:10px">
            <h1 class="cb-trunc" style="max-width:640px;font-size:26px;font-weight:700" title="{{ $contractName }}">{{ $contractName }}</h1>
            <span class="cb-pill">{{ $status->label() }}</span>
            <span class="cb-pill" data-made-by>Created {{ $madeBy['by'] ? 'by '.$madeBy['by'] : '' }}{{ $madeBy['on'] ? ' on '.$madeBy['on'] : '' }}</span>
            @if ($canRename)
                <button type="button" class="cb-ibtn" style="font-size:18px" title="Rename contract" aria-label="Rename contract" @click="open = true"><svg class="cb-i"><use href="#cb-pencil"/></svg></button>
            @endif
            @if ($related !== [] || $canSaveTemplate)
                <div class="acts" style="align-items:center">
                    @if ($canSaveTemplate)
                        <x-filament::button type="button" color="gray" size="sm" icon="heroicon-m-rectangle-group" wire:click="mountAction('saveTemplate')">Save as template</x-filament::button>
                        <span title="Saves this contract’s setup (field groups, settings, products with their prices, and allowance rules) as a template for new contracts. Templates are for staff only, so prices are kept. It never includes people, orders, invoices, addresses or the client contact." style="color:#8e8ea9;display:inline-grid"><svg class="cb-i"><use href="#cb-info"/></svg></span>
                    @endif
                    @foreach ($related as $link)
                        <x-filament::button tag="a" :href="$link['url']" color="gray" size="sm" icon="heroicon-m-arrow-top-right-on-square" icon-position="after">{{ $link['label'] }}</x-filament::button>
                    @endforeach
                </div>
            @endif
        </div>
        <div class="cb-modal" x-show="open" x-cloak @click.self="open = false">
            <form class="cb-box" style="width:440px" role="dialog" aria-modal="true" aria-labelledby="cb-ce-title" @submit.prevent="save()">
                <div class="cb-bh"><span id="cb-ce-title">Rename contract</span><button type="button" class="cb-btn x" @click="open = false" aria-label="Close"><svg class="cb-i"><use href="#cb-close"/></svg></button></div>
                <div class="cb-bb">
                    <label class="l" for="cb-ce-name">Name</label>
                    <input type="text" id="cb-ce-name" x-model="name" maxlength="100">
                    <p class="err" x-show="error" x-text="error" role="alert"></p>
                </div>
                <div class="cb-bf"><button type="button" class="cb-btn" @click="open = false">Cancel</button><button type="submit" class="cb-btn s" :disabled="busy">Save</button></div>
            </form>
        </div>
    </div>

    <div class="cb-tabbar">
        <nav class="cb-tabs-row" aria-label="Contract sections">
            @foreach ($tabs as $item)
                <a href="{{ $item['url'] }}" class="cb-tab {{ $tab === $item['key'] ? 'on' : '' }}" @if ($tab === $item['key']) aria-current="page" @endif>{{ $item['label'] }}</a>
            @endforeach
        </nav>
        @if ($setup !== null && $canGoLive)
            <a href="{{ $goLiveUrl }}" class="cb-golive">Go live</a>
        @endif
    </div>
    @if ($setup !== null && $required !== [])
        <div class="cb-req" role="alert">
            <b>Actions required before Go live</b>
            <ul>@foreach ($required as $item)<li><strong>{{ $item['group'] }}:</strong> {{ $item['text'] }}@if ($item['url']) <x-filament::link :href="$item['url']" size="sm" style="margin-left:6px">{{ $item['link'] }}</x-filament::link>@endif</li>@endforeach</ul>
        </div>
    @endif

    @if (in_array($tab, ['details', 'people', 'preview', 'golive'], true))
        {{-- Drawn by the page under the tabs: the Details form and the People and sites accounts. --}}
    @elseif ($tab === 'history')
        @if ($history === [])
            <div class="cb-soon"><b>No history yet</b>Changes to this contract will be listed here.</div>
        @else
            <table class="cb-tbl">
                <colgroup><col style="width:160px"><col style="width:220px"><col></colgroup>
                <thead><tr><th>When</th><th>Who</th><th>What</th></tr></thead>
                <tbody>
                    @foreach ($history as $row)
                        <tr><td>{{ $row['when'] }}</td><td><span class="cb-trunc" title="{{ $row['who'] }}">{{ $row['who'] }}</span></td><td><span class="cb-trunc" title="{{ $row['what'] }}">{{ $row['what'] }}</span></td></tr>
                    @endforeach
                </tbody>
            </table>
            <p class="cb-ty" style="margin:10px 4px 0;font-size:12px">The latest {{ count($history) }} changes to this contract, newest first.</p>
        @endif
    @else
        @include('filament.staff.contract-builder.structure')
    @endif
</x-contract-builder.shell>
