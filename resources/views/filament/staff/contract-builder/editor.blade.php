{{-- The type grid and the field settings (Basic and Advanced) that the contract page and the component page share. Alpine state lives in cbBuilder(). Text is set with x-text, never as HTML. --}}
<style>
    .cb-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
    .cb-tc{display:flex;gap:14px;align-items:center;padding:14px;border:1px solid var(--line);border-radius:4px;cursor:pointer;background:#fff;text-align:left;font:inherit;color:var(--ink)}
    .cb-tc:hover:not(:disabled),.cb-tc:focus-visible{border-color:var(--p);background:var(--pl);outline:0}
    .cb-tc:disabled{opacity:.55;cursor:not-allowed}
    .cb-tc b{display:block;font-weight:600}
    .cb-tc small{color:var(--mute);font-size:12px}
    .cb-tb{width:40px;height:32px;border-radius:4px;display:grid;place-items:center;border:1px solid;flex:none}
    .cb-tb.sm{width:32px;height:24px}
    .cb-tabs{display:flex;gap:24px;border-bottom:1px solid var(--line);margin-bottom:20px}
    .cb-tabs button{padding:8px 0;border:0;background:none;cursor:pointer;font-size:12px;font-weight:700;letter-spacing:.05em;color:var(--mute);border-bottom:2px solid transparent;margin-bottom:-1px}
    .cb-tabs button.on{color:var(--p);border-bottom-color:var(--p)}
    .cb-q{font-weight:600;font-size:12px;margin:0 0 8px;display:flex;gap:6px;align-items:center}
    .cb-opt{display:flex;gap:8px;align-items:center;padding:9px 12px;border:1px solid var(--line);border-radius:4px;margin-bottom:8px;cursor:pointer}
    .cb-opt.on{border-color:var(--p);background:var(--pl)}
    .cb-sub2{padding:4px 0 2px 4px}
    .cb-kinds{display:flex;gap:6px;margin-bottom:16px}
    .cb-kinds button{padding:8px 10px;border:1px solid var(--line);border-radius:4px;cursor:pointer;font:inherit;font-size:12px;color:var(--mute);background:#fff}
    .cb-kinds button.on{border-color:var(--p);background:var(--pl);color:var(--p);font-weight:600}
</style>

{{-- Which type of field? --}}
<div class="cb-modal" style="z-index:70" x-show="tg.open" x-cloak @click.self="tg.open = false">
    <div class="cb-box" role="dialog" aria-modal="true" aria-labelledby="cb-type-title">
        <div class="cb-bh"><span class="cb-tb sm" style="color:#666687;border-color:#dcdce4"><svg class="cb-i"><use href="#cb-component"/></svg></span><span x-text="tg.title"></span><button type="button" class="cb-btn x" @click="tg.open = false" aria-label="Close"><svg class="cb-i"><use href="#cb-close"/></svg></button></div>
        <div class="cb-bb">
            <h3 id="cb-type-title" style="margin:0 0 18px;font-size:18px;font-weight:700">Select a field</h3>
            <div class="cb-grid">
                <template x-for="t in types" :key="t.key">
                    <button type="button" class="cb-tc" @click="openSettings(tg.card, t.key)">
                        <span class="cb-tb" :style="tiStyle(t.key)"><svg class="cb-i"><use :href="'#cb-t-' + t.key"/></svg></span>
                        <span><b x-text="t.name"></b><small x-text="t.about"></small></span>
                    </button>
                </template>
            </div>
        </div>
    </div>
</div>

{{-- A field: BASIC SETTINGS and ADVANCED SETTINGS --}}
<div class="cb-modal" style="z-index:75" x-show="st.open" x-cloak @click.self="st.open = false">
    <form class="cb-box" role="dialog" aria-modal="true" aria-labelledby="cb-field-title" @submit.prevent="save(false)">
        <div class="cb-bh">
            <span class="cb-tb sm" :style="tiStyle(st.type)"><svg class="cb-i"><use :href="'#cb-t-' + st.type"/></svg></span>
            <span id="cb-field-title" x-text="st.isNew ? ti(st.type).name : st.label"></span>
            <button type="button" class="cb-btn x" @click="st.open = false" aria-label="Close"><svg class="cb-i"><use href="#cb-close"/></svg></button>
        </div>
        <div class="cb-bb">
            <div class="cb-tabs" role="tablist">
                <button type="button" role="tab" :class="{on: st.tab === 0}" :aria-selected="st.tab === 0" @click="st.tab = 0">BASIC SETTINGS</button>
                <button type="button" role="tab" :class="{on: st.tab === 1}" :aria-selected="st.tab === 1" @click="st.tab = 1">ADVANCED SETTINGS</button>
            </div>

            <div x-show="st.tab === 0">
                <label class="l" for="cb-field-name">Name</label>
                <input type="text" id="cb-field-name" x-ref="fieldName" x-model="st.label" maxlength="60" placeholder="e.g. Cost centre">
                <template x-if="st.engine">
                    <div>
                        <label class="l" for="cb-field-tip">Help tip <span class="tip" title="Your own words, shown as this field's (i). Plain text, up to 300 characters."><svg class="cb-i"><use href="#cb-info"/></svg></span></label>
                        <textarea id="cb-field-tip" x-model="st.tip" maxlength="300" rows="3" :readonly="!canEdit"></textarea>
                    </div>
                </template>
                <template x-if="!st.engine && !['relation', 'component'].includes(st.type) && st.mode !== 'person'">
                    <div>
                        <label class="l" for="cb-field-who">Who fills it in?</label>
                        <select id="cb-field-who" x-model="st.filledBy">
                            <option value="">As usual for this field group</option>
                            <option value="southern_uniforms">Southern Uniforms, on the contract's Details tab</option>
                            <option value="client_admin">The client admin, for each person</option>
                            <option value="orderer">The person ordering, on the order form</option>
                        </select>
                    </div>
                </template>
                <div x-show="st.links && st.links.length" style="margin:-6px 0 16px;padding:10px 12px;background:var(--bg);border-radius:4px;font-size:13px;color:var(--mute)">
                    <template x-for="l in st.links" :key="l"><div><svg class="cb-i" style="vertical-align:-3px"><use href="#cb-lock"/></svg> <b>Built in.</b> <span x-text="l"></span></div></template>
                </div>

                {{-- Relation: laid out as Strapi's relation dialog, this field group on the left, the other on the right, the kind between, and the link written out as a sentence. --}}
                <template x-if="st.type === 'relation'">
                    <div>
                        <div class="cb-rel">
                            <div class="cb-rel-box"><span x-text="st.cardName"></span></div>
                            <div class="cb-kinds" role="radiogroup" aria-label="How does it link?">
                                <template x-for="k in [['has_one', 'has one'], ['has_many', 'has many'], ['many_to_many', 'many to many']]" :key="k[0]">
                                    <button type="button" role="radio" :aria-checked="st.settings.kind === k[0]" :class="{on: st.settings.kind === k[0]}" @click="st.settings.kind = k[0]" x-text="k[1]"></button>
                                </template>
                            </div>
                            <div class="cb-rel-box"><label class="sr-only" for="cb-target">To which field group?</label><select id="cb-target" x-model="st.settings.target"><template x-for="n in targets(st.cardName)" :key="n"><option :value="n" x-text="n" :selected="n === st.settings.target"></option></template></select></div>
                        </div>
                        <p class="cb-rel-says" x-show="st.settings.target">
                            <strong x-text="st.cardName"></strong>
                            <span x-text="{has_one: 'has one', has_many: 'has many', many_to_many: 'has many, and each of those has many'}[st.settings.kind] || ''"></span>
                            <strong x-text="st.settings.target"></strong>
                        </p>
                    </div>
                </template>

                {{-- Component --}}
                <template x-if="st.type === 'component'">
                    <div>
                        <label class="l" for="cb-target2">Which component?</label>
                        <select id="cb-target2" x-model="st.settings.target"><template x-for="n in targets(st.cardName)" :key="n"><option :value="n" x-text="n" :selected="n === st.settings.target"></option></template></select>
                        <label class="ck"><input type="checkbox" x-model="st.settings.repeatable"> Repeatable <span class="tip" title="The person can add this group more than once."><svg class="cb-i"><use href="#cb-info"/></svg></span></label>
                    </div>
                </template>

                {{-- Pick list --}}
                <template x-if="st.type === 'choice' && !st.engine">
                    <div>
                        <div class="cb-q">Where do the choices come from? <span class="tip" title="Type the choices, or take them from a pick list on another component. In the library, choices are typed on each contract."><svg class="cb-i"><use href="#cb-info"/></svg></span></div>
                        <select x-model="st.mode" aria-label="Where do the choices come from?">
                            <option value="type" :selected="st.mode === 'type'">I'll type them</option>
                            <option value="from" :selected="st.mode === 'from'" :disabled="!sources().length">From another component › field</option>
                        </select>
                        <div x-show="st.mode === 'from'">
                            <select x-model.number="st.source" aria-label="Choices come from"><template x-for="(s, i) in sources()" :key="i"><option :value="i" x-text="s.label" :selected="i === st.source"></option></template></select>
                        </div>
                        <div x-show="st.mode === 'type' && mode === 'contract'">
                            <label class="l" for="cb-choices">Choices (one per line)</label>
                            <textarea id="cb-choices" rows="3" x-model="st.choices"></textarea>
                        </div>
                        <label class="ck"><input type="checkbox" x-model="st.settings.multiple"> Allow more than one choice</label>
                        <label class="l" for="cb-display">Show as</label>
                        <select id="cb-display" x-model="st.settings.display">
                            <option value="dropdown" :selected="st.settings.display === 'dropdown'">Dropdown</option>
                            <option value="buttons" :selected="st.settings.display === 'buttons'">Buttons</option>
                            <option value="checkboxes" :selected="st.settings.display === 'checkboxes'">Tick boxes</option>
                        </select>
                    </div>
                </template>
                <template x-if="st.type === 'choice' && st.engine">
                    <div>
                        <div class="cb-q">The choices <span class="tip" :title="st.fixed ? 'These choices are set by the portal and cannot be changed.' : 'One choice per line. Other components can take their choices from here.'"><svg class="cb-i"><use href="#cb-info"/></svg></span></div>
                        <textarea rows="4" x-model="st.choices" :readonly="st.fixed" aria-label="Choices, one per line"></textarea>
                    </div>
                </template>

                {{-- Number, money, yes or no --}}
                <template x-if="['number', 'money', 'yes_no'].includes(st.type) && (!st.engine || st.varyOnly)">
                    <div>
                        <div class="cb-q">Is this the same for everyone? <span class="tip" title="It can be different for each choice of a pick list, for example each employment type."><svg class="cb-i"><use href="#cb-info"/></svg></span></div>
                        <template x-if="st.mode === 'keep'"><p style="color:var(--mute);margin:0 0 16px">Different for each… (set in Allowance set-up)</p></template>
                        <template x-if="st.mode !== 'keep'">
                            <div>
                                <select x-model="st.mode" aria-label="Is this the same for everyone?">
                                    <option value="same" :selected="st.mode === 'same'">Same for everyone</option>
                                    <option value="person" :selected="st.mode === 'person'">Different for each person</option>
                                    <option value="vary" :selected="st.mode === 'vary'" :disabled="!sources().length">Different for each department, site or other list…</option>
                                </select>
                                <div x-show="st.mode === 'vary'">
                                    <select x-model.number="st.source" aria-label="Different for each"><template x-for="(s, i) in sources()" :key="i"><option :value="i" x-text="s.label" :selected="i === st.source"></option></template></select>
                                </div>
                            </div>
                        </template>
                    </div>
                </template>

                {{-- File upload --}}
                <template x-if="st.type === 'file'">
                    <div>
                        <div class="cb-q">Accepted file types <span class="tip" title="Only these safe kinds can be chosen. Pictures that can run code (SVG), web pages and programs are never accepted."><svg class="cb-i"><use href="#cb-info"/></svg></span></div>
                        <template x-for="f in fileTypes" :key="f[0]">
                            <label class="ck"><input type="checkbox" :value="f[0]" x-model="st.settings.types"> <span x-text="f[1]"></span></label>
                        </template>
                        <label class="l" for="cb-size">Maximum file size</label>
                        <select id="cb-size" x-model.number="st.settings.max_mb">
                            <template x-for="n in [2, 5, 10]" :key="n"><option :value="n" x-text="n + ' MB'" :selected="n === st.settings.max_mb"></option></template>
                        </select>
                        <label class="ck"><input type="checkbox" x-model="st.settings.multiple"> Allow more than one file</label>
                    </div>
                </template>

                {{-- Long text --}}
                <template x-if="st.type === 'long_text'">
                    <div>
                        <label class="l" for="cb-max">Maximum length</label>
                        <input type="text" id="cb-max" inputmode="numeric" x-model.number="st.settings.max_length">
                    </div>
                </template>
            </div>

            <div x-show="st.tab === 1">
                <label class="ck"><input type="checkbox" x-model="st.required" :disabled="st.engine && (!st.optional || st.hidden)"> Required <span class="tip" x-show="st.engine" :title="st.optional ? 'Done and Go live then need a value here.' : 'The portal always needs a value here.'"><svg class="cb-i"><use href="#cb-info"/></svg></span></label>
                <label class="ck" x-show="st.engine"><input type="checkbox" x-model="st.hidden" :disabled="!!st.hideWhy"> Hide <span class="tip" :title="st.hideWhy || 'Not asked, not checked and not shown anywhere on this contract.'"><svg class="cb-i"><use href="#cb-info"/></svg></span></label>
                <label class="ck" x-show="uniqueTypes.includes(st.type)"><input type="checkbox" x-model="st.unique" :disabled="st.engine"> Unique</label>
                <label class="ck"><input type="checkbox" x-model="st.private" :disabled="st.engine"> Private (staff only) <span class="tip" title="Only Southern Uniforms staff see this field. The person ordering never does."><svg class="cb-i"><use href="#cb-info"/></svg></span></label>
            </div>

            <p class="err" x-show="st.error" x-text="st.error" role="alert"></p>
        </div>
        <div class="cb-bf">
            <button type="button" class="cb-btn" @click="st.open = false">Cancel</button>
            <div style="display:flex;gap:8px">
                <button type="button" class="cb-btn" x-show="st.isNew" :disabled="busy || !canEdit" @click="save(true)"><svg class="cb-i"><use href="#cb-plus"/></svg> Add another field</button>
                <button type="submit" class="cb-btn s" :disabled="busy || !canEdit || ((st.mode === 'from' || st.mode === 'vary') && !sources().length)">Finish</button>
            </div>
        </div>
    </form>
</div>

<div class="cb-toast" :class="{bad: toastBad}" x-show="toastText !== ''" x-cloak role="status" x-text="toastText"></div>

<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
@verbatim
window.cbBuilder = function (cfg) {
    const DEFAULTS = {
        choice: () => ({multiple: false, display: 'dropdown'}),
        file: () => ({types: ['pdf', 'image'], max_mb: 5, multiple: false}),
        long_text: () => ({max_length: 1000}),
    };
    return {
        mode: cfg.mode, types: cfg.types, canEdit: cfg.canEdit, canRename: cfg.canRename || false, names: cfg.componentNames || [], libSources: cfg.sources || [],
        staleText: cfg.stale, contractName: cfg.contractName || '',
        cards: [], library: [], version: 0,
        fileTypes: [['pdf', 'PDF'], ['image', 'Images (JPG, PNG, WebP)'], ['spreadsheet', 'Spreadsheets (CSV, Excel)'], ['word', 'Word documents']],
        uniqueTypes: ['text', 'number', 'money', 'date', 'email', 'phone'],
        busy: false, stale: false, toastText: '', toastBad: false, _toast: null,
        cd: {open: false, code: '', resolve: null}, add: {open: false, error: ''}, ed: {open: false, id: null, name: '', error: ''}, tg: {open: false, card: null, title: ''},
        ce: {open: false, name: '', error: ''},
        st: {open: false, tab: 0, isNew: true, cardId: null, cardName: '', fieldId: null, type: 'text', label: '', required: false, unique: false, private: false, settings: {}, mode: 'type', choices: '', source: 0, engine: false, fixed: false, varyOnly: false, error: ''},
        dragRow: null, overRow: null, dragField: null, overField: null, handleDown: false,

        init() { this.load(cfg); },

        load(res) {
            if (this.mode === 'contract') {
                this.cards = res.board.cards; this.library = res.board.library; this.canEdit = res.board.canEdit;
            } else {
                const e = res.entry;
                this.version = e.version;
                this.cards = [{id: e.slug, name: e.name, nameEdit: e.name, stage: e.stageName, renamable: e.renamable, locked: false, component: e.kind === 'ready' ? e.key : null, fields: e.fields.map(f => ({
                    ...f, label: f.label, engine: f.builtIn, own: !f.builtIn, fixed: false, varyOnly: false, varySetIn: false, from: f.from, vary: f.vary,
                }))}];
            }
        },

        card(id) { return this.cards.find(c => c.id === id); },
        ti(key) { return this.types.find(t => t.key === key) || this.types[0]; },
        tiStyle(key) { const c = this.ti(key).color; return 'color:' + c + ';border-color:' + c + '33;background:' + c + '12'; },
        targets(own) { return this.names.filter(n => n !== own); },

        /** Pick lists (and built-in lists) of the other components: what a field may take its choices from. */
        sources() {
            if (this.mode === 'library') { return this.libSources; }
            const out = [];
            this.cards.forEach(c => { if (c.id === this.st.cardId) { return; } c.fields.forEach(f => { if (f.type === 'choice' || f.list) { out.push({card: c.id, field: f.id, label: c.name + ' › ' + f.label}); } }); });
            return out;
        },

        fieldNote(c, f) {
            const t = this.ti(f.type).name, s = f.settings || {};
            if (f.from) { const src = this.mode === 'contract' ? this.card(f.from.card) : null; const sf = src && src.fields.find(x => x.id === f.from.field); return t + ' · from ' + (src ? src.name + ' › ' + (sf ? sf.label : '') : f.from.component + ' › ' + f.from.field); }
            if (f.vary) { const src = this.mode === 'contract' ? this.card(f.vary.card) : null; const sf = src && src.fields.find(x => x.id === f.vary.field); return t + ' · different for each ' + (src ? (sf ? sf.label : '') : f.vary.field); }
            if (f.varySetIn) { return t + ' · different for each, set in Allowance set-up'; }
            if (f.type === 'relation') { return t + ' · ' + (s.target || '') + ' (' + ({has_one: 'one', has_many: 'many', many_to_many: 'many to many'}[s.kind] || '') + ')'; }
            if (f.type === 'component') { return t + ' · ' + (s.target || '') + (s.repeatable ? ' (repeatable)' : ''); }
            if (f.type === 'file') { return t + ' · up to ' + (s.max_mb || 5) + ' MB'; }
            if (f.type === 'choice' && s.multiple) { return t + ' · several'; }
            return t;
        },

        // ---- talking to the server ----
        fargs(cardId, ...rest) { return this.mode === 'contract' ? [cardId, ...rest] : rest; },
        // The shared library's structure changes ask for a fresh one-time code, for each change (owner decision Q-03).
        askCode() {
            return new Promise(resolve => { this.cd = {open: true, code: '', resolve: resolve}; this.$nextTick(() => this.$refs.cdCode && this.$refs.cdCode.focus()); });
        },
        endCode(code) { const r = this.cd.resolve; this.cd = {open: false, code: '', resolve: null}; r && r(code); },
        async call(method, args) {
            if (this.mode === 'library' && ['saveField', 'removeField', 'reorderFields', 'renameComponent'].includes(method)) {
                const code = await this.askCode();
                if (code === null) { return {ok: false, message: '', entry: null}; }
                args = [...args, code];
            }
            this.busy = true;
            let res;
            try { res = await this.$wire[method](...args); }
            catch (e) { res = {ok: false, message: 'That could not be saved. Reload and try again.', board: this.mode === 'contract' ? {cards: this.cards, library: this.library, canEdit: this.canEdit} : null, entry: null}; }
            this.busy = false;
            if ((this.mode === 'contract' && res.board) || (this.mode === 'library' && res.entry)) { this.load(res); }
            this.stale = !res.ok && (res.message || '').startsWith('Someone else changed');
            if (!res.ok && !this.st.open && !this.add.open && !this.ed.open) { this.toast(res.message, true); }
            return res;
        },
        async reload() { const res = await this.call('reload', []); if (res.ok) { this.stale = false; this.toast('Reloaded'); } },
        toast(text, bad = false) { if (!text) { return; } this.toastText = text; this.toastBad = bad; clearTimeout(this._toast); this._toast = setTimeout(() => this.toastText = '', 2800); },

        // ---- the contract's components ----
        openAdd() { if (this.canEdit) { this.add.error = ''; this.add.open = true; } },
        async addComponent(item) {
            if (item.disabled || item.used) { return; }
            const res = await this.call('addComponent', [item.ref]);
            if (res.ok) { this.add.open = false; this.add.error = ''; this.toast(res.message); } else { this.add.error = res.message; }
        },
        async removeCard(c) { const res = await this.call('removeCard', [c.id]); this.toast(res.message, !res.ok); },
        openEditor(c) { this.ed = {open: true, id: c.id, name: c.name, error: ''}; },
        async finishEditor() {
            const c = this.card(this.ed.id);
            if (c && c.renamable && this.ed.name.trim() !== '' && this.ed.name !== c.name) {
                const res = await this.call('renameCard', [c.id, this.ed.name]);
                if (!res.ok) { this.ed.error = res.message; return; }
            }
            this.ed.open = false;
        },
        async finishName(c) {
            const name = c.nameEdit.trim();
            if (name === '' || name === c.name) { return; }
            const res = await this.call('renameComponent', [name]);
            if (!res.ok) { this.toast(res.message, true); }
        },
        openContractEdit() { this.ce = {open: true, name: this.contractName, error: ''}; },
        async saveContract() {
            const res = await this.$wire.renameContract(this.ce.name);
            if (!res.ok) { this.ce.error = res.message; return; }
            window.location.reload();
        },

        // ---- drag to reorder (a keyboard fallback on every handle) ----
        rowStart(e, i) { if (!this.handleDown || !this.canEdit) { e.preventDefault(); return; } this.dragRow = i; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', 'row'); },
        rowOver(e, i) { if (this.dragRow !== null) { e.preventDefault(); this.overRow = i; } },
        rowEnd() { this.dragRow = null; this.overRow = null; this.handleDown = false; },
        rowDrop(e, i) { e.preventDefault(); const from = this.dragRow; this.rowEnd(); if (from !== null && from !== i) { this.moveRow(from, i); } },
        async moveRow(from, to) {
            if (!this.canEdit || to < 0 || to >= this.cards.length) { return; }
            let cards = [...this.cards]; const [x] = cards.splice(from, 1); cards.splice(to, 0, x);
            // A card inside another (Sites inside People and places) always moves with it, straight after it.
            const inner = cards.filter(c => c.within); cards = cards.filter(c => !c.within).flatMap(c => [c, ...inner.filter(n => n.within === c.id)]);
            this.cards = cards;
            const res = await this.call('reorder', [cards.map(c => c.id)]);
            this.toast(res.message, !res.ok);
            this.$nextTick(() => { const h = this.$root.querySelector('[data-row="' + CSS.escape(x.id) + '"] .cb-h'); if (h) { h.focus(); } });
        },
        fieldStart(e, i) { if (!this.handleDown || !this.canEdit) { e.preventDefault(); return; } e.stopPropagation(); this.dragField = i; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', 'field'); },
        fieldOver(e, i) { if (this.dragField !== null) { e.preventDefault(); this.overField = i; } },
        fieldEnd() { this.dragField = null; this.overField = null; this.handleDown = false; },
        fieldDrop(e, c, i) { e.preventDefault(); const from = this.dragField; this.fieldEnd(); if (from !== null && from !== i) { this.moveField(c, from, i); } },
        async moveField(c, from, to) {
            if (!this.canEdit || to < 0 || to >= c.fields.length) { return; }
            const ids = c.fields.map(f => f.id); const [x] = ids.splice(from, 1); ids.splice(to, 0, x);
            c.fields = ids.map(id => c.fields.find(f => f.id === id));
            const res = await this.call('reorderFields', this.fargs(c.id, ids));
            this.toast(res.message, !res.ok);
        },

        // ---- fields ----
        openTypes(c) { if (!this.canEdit) { return; } this.tg = {open: true, card: c, title: c.name}; },
        openField(c, f) { if (this.mode === 'library' && f.engine) { return; } this.openSettings(c, f.type, f); },
        openSettings(c, type, f = null) {
            const base = DEFAULTS[type] ? DEFAULTS[type]() : (type === 'relation' ? {kind: 'has_one', target: this.targets(c.name)[0] || ''} : (type === 'component' ? {target: this.targets(c.name)[0] || '', repeatable: false} : {}));
            const settings = {...base, ...(f ? {...f.settings} : {})};
            let mode = 'type', source = 0;
            if (f && f.from) { mode = 'from'; }
            if (['number', 'money', 'yes_no'].includes(type)) { mode = f && f.vary ? 'vary' : (f && f.varySetIn ? 'keep' : (f && f.filledBy === 'client_admin' ? 'person' : 'same')); }
            this.st = {open: true, tab: 0, isNew: !f, cardId: c.id, cardName: c.name, fieldId: f ? f.id : null, type, label: f ? f.label : '', required: f ? f.required : false, hidden: f ? !!f.hidden : false, tip: f ? (f.tip || '') : '', optional: f ? !!f.optional : false, hideWhy: f ? (f.hideWhy || '') : '', unique: f ? f.unique : false, private: f ? f.private : false, filledBy: f ? (f.filledBy || '') : '',
                settings, mode, links: f ? (f.links || []) : [], choices: f ? f.choices.join('\n') : '', source, engine: f ? f.engine : false, fixed: f ? f.fixed : false, varyOnly: f ? f.varyOnly : false, error: ''};
            const ref = f && (f.from || f.vary);
            if (ref) {
                const at = this.sources().findIndex(s => this.mode === 'contract' ? (s.card === ref.card && s.field === ref.field) : (s.component === ref.component && s.field === ref.field));
                this.st.source = at < 0 ? 0 : at;
            }
            this.tg.open = false;
            this.$nextTick(() => this.$refs.fieldName && this.$refs.fieldName.focus());
        },
        async save(more) {
            const st = this.st;
            if (st.type === 'long_text' && !Number.isInteger(st.settings.max_length)) { st.error = 'The maximum length is a whole number.'; return; }
            const pick = (st.mode === 'from' || st.mode === 'vary') ? this.sources()[st.source] : null;
            const input = {type: st.type, label: st.label, required: st.required, ...(st.engine ? {hidden: st.hidden, tip: st.tip} : {}), unique: st.unique, private: st.private, filled_by: st.mode === 'person' ? 'client_admin' : (st.filledBy || null), settings: {...st.settings}, mode: st.engine && st.type !== 'choice' ? 'keep' : (st.mode === 'person' ? 'same' : st.mode), choices: st.choices,
                source: pick ? (this.mode === 'contract' ? {card: pick.card, field: pick.field} : {component: pick.component, field: pick.field}) : null};
            const res = await this.call('saveField', this.fargs(st.cardId, st.isNew ? null : st.fieldId, input));
            if (!res.ok) { st.error = res.message; return; }
            this.toast(res.message);
            const c = this.card(st.cardId) || this.cards[0];
            st.open = false;
            if (more && c) { this.tg = {open: true, card: c, title: c.name}; }
        },
        async removeField(c, f) { const res = await this.call('removeField', this.fargs(c.id, f.id)); this.toast(res.message, !res.ok); },
    };
};
@endverbatim
</script>
