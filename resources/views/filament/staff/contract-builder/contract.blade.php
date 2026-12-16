<x-contract-builder.shell :shell="$shell" :active="$slug" active-kind="contract">
    @include('filament.staff.contract-builder._styles')
    <div x-data="cbBuilder(@js(['mode' => 'contract', 'board' => $board, 'types' => $board['types'], 'canEdit' => $board['canEdit'], 'canRename' => $canRename, 'componentNames' => $componentNames, 'stale' => $stale, 'contractName' => $contractName]))" wire:ignore
         @keydown.escape.window="add.open = ed.open = tg.open = st.open = ce.open = false" x-cloak>
        <div class="cb-stale" x-show="stale" role="alert"><span x-text="staleText"></span> <button type="button" class="cb-btn" @click="reload()">Reload</button></div>

        <div class="cb-top">
            <h1>{{ $contractName }}</h1>
            <button type="button" class="cb-ibtn" style="font-size:18px" :disabled="!canRename" title="Edit contract" aria-label="Edit contract" @click="openContractEdit()"><svg class="cb-i"><use href="#cb-pencil"/></svg></button>
            <div class="acts"><button type="button" class="cb-btn p" :disabled="!canEdit" @click="openAdd()">+ Add a component</button></div>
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
                        <div class="cb-nm" style="min-width:0"><span x-text="c.name"></span> <span class="cb-ty" style="font-weight:400;font-size:12px" x-text="'· ' + c.stage"></span></div>
                        <div class="cb-chips"><template x-for="f in c.fields" :key="f.id"><span x-text="f.label"></span></template><em x-show="!c.fields.length">No fields yet</em></div>
                    </div>
                    <span class="cb-r">
                        <button type="button" :aria-label="'Edit ' + c.name" title="Edit" @click="openEditor(c)"><svg class="cb-i"><use href="#cb-pencil"/></svg></button>
                        <span x-show="c.locked" title="Every contract needs this, so it can’t be removed." style="display:grid;place-items:center;padding:6px"><svg class="cb-i"><use href="#cb-lock"/></svg></span>
                        <button type="button" x-show="!c.locked" :disabled="!canEdit || busy" :aria-label="'Remove ' + c.name + ' from this contract'" title="Remove from this contract" @click="removeCard(c)"><svg class="cb-i"><use href="#cb-trash"/></svg></button>
                    </span>
                </div>
            </template>
            <div class="cb-empty" x-show="!cards.length">No components yet</div>
        </div>

        {{-- Add a component: the library components this contract does not have yet --}}
        <div class="cb-modal" x-show="add.open" x-cloak @click.self="add.open = false">
            <div class="cb-box" role="dialog" aria-modal="true" aria-labelledby="cb-add-title">
                <div class="cb-bh"><span class="cb-tb sm" style="color:#666687;border-color:#dcdce4;background:#fff"><svg class="cb-i"><use href="#cb-component"/></svg></span><span>{{ $contractName }}</span><button type="button" class="cb-btn x" @click="add.open = false" aria-label="Close"><svg class="cb-i"><use href="#cb-close"/></svg></button></div>
                <div class="cb-bb">
                    <h3 id="cb-add-title" style="margin:0 0 18px;font-size:18px;font-weight:700">Add a component</h3>
                    <div role="alert" x-show="add.error" x-text="add.error" style="margin:0 0 14px;padding:10px 12px;border-radius:4px;background:#fcecea;color:#b72b1a;font-size:13px"></div>
                    <div class="cb-grid">
                        <template x-for="item in library.filter(l => !l.used)" :key="item.ref">
                            <button type="button" class="cb-tc" :disabled="item.disabled || busy" @click="addComponent(item)">
                                <span class="cb-tb" style="color:#666687;border-color:#dcdce4;background:#fff"><svg class="cb-i"><use href="#cb-component"/></svg></span>
                                <span><b x-text="item.name"></b><small x-text="item.hint || (item.count + (item.count === 1 ? ' field' : ' fields') + ' · ' + item.stage)"></small></span>
                            </button>
                        </template>
                    </div>
                    <div style="color:var(--mute)" x-show="!library.filter(l => !l.used).length">Every component is already in this contract.</div>
                </div>
            </div>
        </div>

        {{-- The component editor: name, fields and one "+ Add field" --}}
        <div class="cb-modal" x-show="ed.open" x-cloak @click.self="ed.open = false">
            <div class="cb-box" role="dialog" aria-modal="true" aria-labelledby="cb-ed-title">
                <div class="cb-bh"><span class="cb-tb sm" style="color:#666687;border-color:#dcdce4;background:#fff"><svg class="cb-i"><use href="#cb-component"/></svg></span><span id="cb-ed-title">Edit component</span>
                    <span class="tip" style="margin-left:2px" title="What you change here is for this contract only. To change the shared component, use the Components list."><svg class="cb-i"><use href="#cb-info"/></svg></span>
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

        {{-- Edit the contract --}}
        <div class="cb-modal" x-show="ce.open" x-cloak @click.self="ce.open = false">
            <form class="cb-box" style="width:440px" role="dialog" aria-modal="true" aria-labelledby="cb-ce-title" @submit.prevent="saveContract()">
                <div class="cb-bh"><span id="cb-ce-title">Edit contract</span><button type="button" class="cb-btn x" @click="ce.open = false" aria-label="Close"><svg class="cb-i"><use href="#cb-close"/></svg></button></div>
                <div class="cb-bb">
                    <label class="l" for="cb-ce-name">Name</label>
                    <input type="text" id="cb-ce-name" x-model="ce.name" maxlength="100">
                    <p class="err" x-show="ce.error" x-text="ce.error" role="alert"></p>
                </div>
                <div class="cb-bf"><button type="button" class="cb-btn" @click="ce.open = false">Cancel</button><button type="submit" class="cb-btn s">Finish</button></div>
            </form>
        </div>

        @include('filament.staff.contract-builder.editor')
    </div>
</x-contract-builder.shell>
