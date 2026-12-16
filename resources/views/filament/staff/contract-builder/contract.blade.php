<x-contract-builder.shell :back="['url' => $backUrl, 'label' => 'Contracts']">
    @include('filament.staff.contract-builder._styles')
    <style>
        .cb-sg{background:#fff;border:1px solid var(--line);border-radius:10px;padding:18px 20px 8px;margin-bottom:20px;box-shadow:0 1px 3px rgba(33,33,52,.06)}
        .cb-sg-head{display:flex;gap:16px;align-items:flex-start;justify-content:space-between}
        .cb-sg-head h2{margin:0;font-size:16px;font-weight:700}
        .cb-sg-head p{margin:2px 0 0;color:var(--mute)}
        .cb-sg-bar{display:flex;align-items:center;gap:12px;margin:14px 0 6px;color:var(--mute);font-size:13px}
        .cb-sg-bar i{flex:1;max-width:220px;height:6px;border-radius:99px;background:#eaeaef;overflow:hidden}
        .cb-sg-bar b{display:block;height:100%;background:#328048;border-radius:99px}
        .cb-sg ol{list-style:none;margin:6px 0 0;padding:0}
        .cb-sg li{border-top:1px solid #f0f0f5}
        .cb-sg li.on{background:#fafafc;border-radius:8px;border-top-color:transparent}
        .cb-sg-row{all:unset;box-sizing:border-box;display:flex;align-items:center;gap:12px;width:100%;padding:12px 8px;cursor:pointer;border-radius:8px}
        .cb-sg-row:focus-visible{outline:2px solid var(--p)}
        .cb-sg-dot{width:24px;height:24px;border-radius:50%;border:1.5px dashed #a5a5ba;display:grid;place-items:center;font-size:12px;font-weight:700;color:var(--mute);flex:none}
        .cb-sg li.done .cb-sg-dot{border:0;background:#328048;color:#fff}
        .cb-sg-t{font-weight:600;flex:1}
        .cb-sg li.done .cb-sg-t{color:var(--mute)}
        .cb-sg-s{font-size:12px;color:var(--mute)}
        .cb-sg li:not(.done) .cb-sg-s{color:#b45309;font-weight:600}
        .cb-sg-body{padding:0 8px 16px 44px}
        .cb-sg-body p{margin:0 0 8px;color:var(--mute)}
        .cb-sg-body ul{margin:0 0 12px;padding-left:18px;list-style:disc;display:grid;gap:4px}
        .cb-sg-body a.cb-btn{text-decoration:none}
        .cb-req{background:#fffbeb;border:1px solid #fde68a;color:#78350f;border-radius:8px;padding:10px 14px;margin:8px 0}
        .cb-soon{background:#fff;border:1px dashed #c0c0cf;border-radius:8px;padding:56px 24px;text-align:center;color:var(--mute)}
        .cb-soon b{display:block;color:var(--ink);font-size:16px;margin-bottom:4px}
        .cb-tbl{width:100%;border-collapse:collapse;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 1px 4px rgba(33,33,52,.1);table-layout:fixed}
        .cb-tbl th{text-align:left;font-size:11px;letter-spacing:.05em;text-transform:uppercase;color:var(--mute);padding:10px 16px;border-bottom:1px solid var(--line);background:#fafafc}
        .cb-tbl td{padding:12px 16px;border-bottom:1px solid #f0f0f5}
        .cb-tabs{margin:0 0 20px}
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
            @if ($related !== [])
                <div class="acts">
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

    @if ($guide !== [])
        @php($doneCount = collect($guide)->where('done', true)->count())
        @php($firstOpen = collect($guide)->search(fn (array $step): bool => ! $step['done']))
        <section class="cb-sg" aria-labelledby="cb-sg-title" x-data="{ open: @js($firstOpen === false ? null : $firstOpen) }">
            <div class="cb-sg-head">
                <div>
                    <h2 id="cb-sg-title">Setup guide</h2>
                    <p>This contract is a draft. Clients cannot see it yet. Finish these steps, then press Go live.</p>
                </div>
                @if ($canGoLive)
                    <button type="button" class="cb-btn {{ $doneCount === count($guide) ? 's' : '' }}" wire:click="goLive" wire:loading.attr="disabled" wire:target="goLive">
                        <span wire:loading.remove wire:target="goLive">Go live</span><span wire:loading wire:target="goLive">Checking…</span>
                    </button>
                @endif
            </div>
            <div class="cb-sg-bar"><span>{{ $doneCount }} of {{ count($guide) }} steps done</span><i><b style="width:{{ (int) round($doneCount / count($guide) * 100) }}%"></b></i></div>
            @if ($required !== [])
                <div class="cb-req" role="alert"><b>Actions required before Go live.</b> Finish the steps marked below.</div>
            @endif
            <ol>
                @foreach ($guide as $index => $step)
                    <li class="{{ $step['done'] ? 'done' : '' }}" :class="open === {{ $index }} && 'on'">
                        <button type="button" class="cb-sg-row" @click="open = open === {{ $index }} ? null : {{ $index }}" :aria-expanded="open === {{ $index }}">
                            <span class="cb-sg-dot" aria-hidden="true">@if ($step['done'])<svg viewBox="0 0 16 16" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M3.5 8.5l3 3 6-7"/></svg>@else{{ $index + 1 }}@endif</span>
                            <span class="cb-sg-t">{{ $step['label'] }}</span>
                            <span class="cb-sg-s">{{ $step['done'] ? 'Done' : (count($step['missing']) === 0 ? 'To do' : count($step['missing']).' to do') }}</span>
                        </button>
                        <div class="cb-sg-body" x-show="open === {{ $index }}" x-cloak>
                            <p>{{ $step['about'] }}</p>
                            @if ($step['missing'] !== [])
                                <ul>@foreach ($step['missing'] as $line)<li>{{ $line }}</li>@endforeach</ul>
                            @endif
                            @if ($step['url'])
                                <a class="cb-btn {{ $step['done'] ? '' : 's' }}" href="{{ $step['url'] }}">{{ $step['button'] }}</a>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
        </section>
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
                <div class="cb-row" role="listitem" draggable="true" :data-row="c.id" :class="{drag: dragRow === i, over: overRow === i}"
                     @dragstart="rowStart($event, i)" @dragend="rowEnd()" @dragover="rowOver($event, i)" @dragleave="overRow = null" @drop="rowDrop($event, i)">
                    <button type="button" class="cb-h" :disabled="!canEdit" :aria-label="'Move ' + c.name + ' (drag, or use the up and down arrow keys)'" @pointerdown="handleDown = true" @pointerup="handleDown = false"
                            @keydown.arrow-up.prevent="moveRow(i, i - 1)" @keydown.arrow-down.prevent="moveRow(i, i + 1)">
                        <svg width="12" height="16" viewBox="0 0 12 16" fill="currentColor" aria-hidden="true"><circle cx="3" cy="3" r="1.4"/><circle cx="9" cy="3" r="1.4"/><circle cx="3" cy="8" r="1.4"/><circle cx="9" cy="8" r="1.4"/><circle cx="3" cy="13" r="1.4"/><circle cx="9" cy="13" r="1.4"/></svg>
                    </button>
                    <span class="cb-tb" style="color:#666687;border-color:#dcdce4;background:#fff"><svg class="cb-i"><use href="#cb-component"/></svg></span>
                    <div style="flex:1;min-width:0">
                        <div class="cb-nm" style="min-width:0;display:flex;align-items:center;gap:8px"><span class="cb-trunc" x-text="c.name" :title="c.name"></span> <span x-show="c.locked" title="Every contract needs this, so it can’t be removed. You can rename it, move it and add your own fields." style="flex:none"><x-filament::badge color="gray" size="sm" icon="heroicon-m-lock-closed">Required</x-filament::badge></span> <span class="cb-ty" style="font-weight:400;font-size:12px;flex:none" x-text="'· ' + c.stage"></span></div>
                        <div class="cb-chips"><template x-for="f in c.fields" :key="f.id"><span x-text="f.label"></span></template><em x-show="!c.fields.length">No fields yet</em></div>
                    </div>
                    <span class="cb-r">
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
