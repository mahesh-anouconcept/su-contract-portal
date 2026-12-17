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
        .cb-tabs{margin:0 0 20px}
        .cb-fill{font-size:13px;font-weight:600;color:var(--p);text-decoration:none;margin-right:6px;white-space:nowrap}
        .cb-fill:hover{text-decoration:underline}
    </style>

    <div x-data="{open: false, name: @js($contractName), error: '', busy: false,
            async save() { this.busy = true; this.error = ''; const r = await $wire.renameContract(this.name); this.busy = false; if (r.ok) { window.location.reload(); } else { this.error = r.message; } }}"
         @keydown.escape.window="open = false">
        <div class="cb-top" style="margin-bottom:12px">
            <h1 class="cb-trunc" style="max-width:640px" title="{{ $contractName }}">{{ $contractName }}</h1>
            <x-filament::badge :color="$status->color()">{{ $status->label() }}</x-filament::badge>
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

    @if ($setup !== null)
        <div class="cb-bar" role="status">
            <div class="cb-bar-t">
                <b>Setup guide</b>
                <span>Draft. Clients cannot see it yet. {{ $setup['done'] }} of {{ $setup['total'] }} steps done.</span>
                @if ($setup['next'] && $setup['next']['url'])
                    <x-filament::link :href="$setup['next']['url']" size="sm">Continue: {{ $setup['next']['label'] }}</x-filament::link>
                @endif
            </div>
            @if ($canGoLive)
                <x-filament::button :color="$setup['done'] === $setup['total'] ? 'primary' : 'gray'" wire:click="goLive" wire:loading.attr="disabled" wire:target="goLive">Go live</x-filament::button>
            @endif
        </div>
        @if ($required !== [])
            <div class="cb-req" role="alert">
                <b>Actions required before Go live</b>
                <ul>@foreach ($required as $item)<li><strong>{{ $item['group'] }}:</strong> {{ $item['text'] }}@if ($item['url']) <x-filament::link :href="$item['url']" size="sm" style="margin-left:6px">{{ $item['link'] }}</x-filament::link>@endif</li>@endforeach</ul>
            </div>
        @endif
    @endif

    <x-filament::tabs class="cb-tabs" label="Contract sections">
        @foreach ($tabs as $item)
            <x-filament::tabs.item :href="$item['url']" :active="$tab === $item['key']" tag="a">{{ $item['label'] }}</x-filament::tabs.item>
        @endforeach
    </x-filament::tabs>

    @if ($tab === 'details' || $tab === 'people')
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
    <div x-data="cbBuilder(@js(['mode' => 'contract', 'board' => $board, 'types' => $board['types'], 'canEdit' => $board['canEdit'], 'canRename' => false, 'componentNames' => $componentNames, 'stale' => $stale, 'contractName' => $contractName]))" wire:ignore
         @keydown.escape.window="add.open = ed.open = tg.open = st.open = false" x-cloak>
        <div class="cb-stale" x-show="stale" role="alert"><span x-text="staleText"></span> <button type="button" class="cb-btn" @click="reload()">Reload</button></div>

        <div style="display:flex;align-items:center;margin-bottom:12px">
            <span class="cb-ty">The field groups this contract uses, in order.</span>
            <div class="acts" style="margin-left:auto"><button type="button" class="cb-btn p" :disabled="!canEdit || busy" @click="openAdd()">+ Add a field group</button></div>
        </div>
        <div class="cb-list" role="list">
            <template x-for="(c, i) in cards" :key="c.id">
                <div class="cb-row" role="listitem" :draggable="!c.within" :data-row="c.id" :data-within="c.within || null" :class="{drag: dragRow === i, over: overRow === i}" :style="c.within ? 'padding-left:56px;background:#fafafc' : ''"
                     @dragstart="c.within ? $event.preventDefault() : rowStart($event, i)" @dragend="rowEnd()" @dragover="rowOver($event, i)" @dragleave="overRow = null" @drop="rowDrop($event, i)">
                    <button type="button" class="cb-h" x-show="!c.within" :disabled="!canEdit" :aria-label="'Move ' + c.name + ' (drag, or use the up and down arrow keys)'" @pointerdown="handleDown = true" @pointerup="handleDown = false"
                            @keydown.arrow-up.prevent="moveRow(i, i - 1)" @keydown.arrow-down.prevent="moveRow(i, i + 1)">
                        <svg width="12" height="16" viewBox="0 0 12 16" fill="currentColor" aria-hidden="true"><circle cx="3" cy="3" r="1.4"/><circle cx="9" cy="3" r="1.4"/><circle cx="3" cy="8" r="1.4"/><circle cx="9" cy="8" r="1.4"/><circle cx="3" cy="13" r="1.4"/><circle cx="9" cy="13" r="1.4"/></svg>
                    </button>
                    <span class="cb-tb" style="color:#666687;border-color:#dcdce4;background:#fff"><svg class="cb-i"><use href="#cb-component"/></svg></span>
                    <div style="flex:1;min-width:0">
                        <div class="cb-nm" style="min-width:0;display:flex;align-items:center;gap:8px"><span class="cb-trunc" x-text="c.name" :title="c.name"></span> <span x-show="c.locked" title="Every contract needs this, so it can’t be removed. You can rename it, move it and add your own fields." style="flex:none"><x-filament::badge color="gray" size="sm" icon="heroicon-m-lock-closed">Required</x-filament::badge></span> <span class="cb-ty" style="font-weight:400;font-size:12px;flex:none" x-text="c.within ? '· part of ' + (card(c.within) || {}).name : '· ' + c.stage"></span></div>
                        <div class="cb-chips"><template x-for="f in c.fields" :key="f.id"><span x-text="f.label"></span></template><em x-show="!c.fields.length">No fields yet</em></div>
                    </div>
                    <span class="cb-r">
                        <a x-data="{ urls: @js((object) $fillUrls) }" x-show="urls[c.component]" :href="urls[c.component]" class="cb-fill">Fill in</a>
                        <button type="button" :aria-label="'Edit ' + c.name" title="Edit" @click="openEditor(c)"><svg class="cb-i"><use href="#cb-pencil"/></svg></button>
                        <span x-show="c.locked" aria-hidden="true" style="display:inline-block;width:28px;height:28px"></span>
                        <button type="button" x-show="!c.locked" :disabled="!canEdit || busy" :aria-label="'Remove ' + c.name + ' from this contract'" title="Remove from this contract" @click="removeCard(c)"><svg class="cb-i"><use href="#cb-trash"/></svg></button>
                    </span>
                </div>
            </template>
            <div class="cb-empty" x-show="!cards.length">No field groups yet</div>
        </div>

    {{-- Add a field group: the library components this contract does not have yet --}}
    <div class="cb-modal" x-show="add.open" x-cloak @click.self="add.open = false">
        <div class="cb-box" role="dialog" aria-modal="true" aria-labelledby="cb-add-title">
            <div class="cb-bh"><span class="cb-tb sm" style="color:#666687;border-color:#dcdce4;background:#fff"><svg class="cb-i"><use href="#cb-component"/></svg></span><span>{{ $contractName }}</span><button type="button" class="cb-btn x" @click="add.open = false" aria-label="Close"><svg class="cb-i"><use href="#cb-close"/></svg></button></div>
            <div class="cb-bb">
                <h3 id="cb-add-title" style="margin:0 0 18px;font-size:18px;font-weight:700">Add a field group</h3>
                <div role="alert" x-show="add.error" x-text="add.error" style="margin:0 0 14px;padding:10px 12px;border-radius:4px;background:#fcecea;color:#b72b1a;font-size:13px"></div>
                <div class="cb-grid">
                    <template x-for="item in library.filter(l => !l.used && !l.required)" :key="item.ref">
                        <button type="button" class="cb-tc" :disabled="item.disabled || busy" @click="addComponent(item)">
                            <span class="cb-tb" style="color:#666687;border-color:#dcdce4;background:#fff"><svg class="cb-i"><use href="#cb-component"/></svg></span>
                            <span><b x-text="item.name"></b><small x-text="item.hint || (item.count + (item.count === 1 ? ' field' : ' fields') + ' · ' + item.stage)"></small></span>
                        </button>
                    </template>
                </div>
                <div style="color:var(--mute)" x-show="!library.filter(l => !l.used && !l.required).length">Every field group is already in this contract.</div>
            </div>
        </div>
    </div>

    {{-- The field group editor: name, fields and one "+ Add field" --}}
    <div class="cb-modal" x-show="ed.open" x-cloak @click.self="ed.open = false">
        <div class="cb-box" role="dialog" aria-modal="true" aria-labelledby="cb-ed-title">
            <div class="cb-bh"><span class="cb-tb sm" style="color:#666687;border-color:#dcdce4;background:#fff"><svg class="cb-i"><use href="#cb-component"/></svg></span><span id="cb-ed-title">Edit field group</span>
                <span class="tip" style="margin-left:2px" title="What you change here is for this contract only. To change the shared field group, use Contracts › Field groups."><svg class="cb-i"><use href="#cb-info"/></svg></span>
                <button type="button" class="cb-btn x" @click="ed.open = false" aria-label="Close"><svg class="cb-i"><use href="#cb-close"/></svg></button></div>
            <div class="cb-bb">
                <template x-if="card(ed.id)">
                    <div>
                        <label class="l" for="cb-ed-name">Name</label>
                        <input type="text" id="cb-ed-name" x-model="ed.name" maxlength="60" :readonly="!card(ed.id).renamable || !canEdit">
                        <div style="display:flex;align-items:center;margin:6px 0 10px">
                            <label class="l" style="margin:0">Fields</label>
                            <button type="button" class="cb-btn p" style="margin-left:auto" :disabled="!canEdit" @click="openTypes(card(ed.id))">+ Add field</button>
                        </div>
                        <div class="cb-list" style="box-shadow:none;border:1px solid var(--line)" role="list">
                            <template x-for="(f, i) in card(ed.id).fields" :key="f.id">
                                @include('filament.staff.contract-builder._rows', ['c' => 'card(ed.id)'])
                            </template>
                            <div class="cb-empty" style="padding:18px" x-show="!card(ed.id).fields.length">No fields yet</div>
                        </div>
                        <p class="err" style="margin-top:12px" x-show="ed.error" x-text="ed.error" role="alert"></p>
                    </div>
                </template>
            </div>
            <div class="cb-bf"><span></span><button type="button" class="cb-btn s" :disabled="busy" @click="finishEditor()">Finish</button></div>
        </div>
    </div>


        @include('filament.staff.contract-builder.editor')
    </div>
    @endif
</x-contract-builder.shell>
