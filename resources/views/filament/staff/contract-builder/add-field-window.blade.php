{{-- The one "Add a field" window, used by Structure and by every Details step. Strapi style: a grid of field types, then the field's settings on a Basic and an Advanced tab.
     Needs $afw (AddFieldWindow::config) and $mode ('structure' or 'details'). Open it with the browser event `afw-open` ({card, edit?, about?, name?, type?}). Saving needs a fresh one-time code. --}}
@once
    <style>
        .afw-ov{position:fixed;inset:0;background:rgba(17,24,39,.45);display:flex;align-items:center;justify-content:center;z-index:70;padding:16px}
        .afw-dlg{background:#fff;border-radius:14px;width:100%;max-width:720px;box-sizing:border-box;display:flex;flex-direction:column;max-height:92vh;overflow:hidden;font-family:inherit;color:#111827;font-size:14px}
        .afw-hd{padding:18px 22px 0;display:flex;flex-direction:column;gap:12px}
        .afw-hd h2{margin:0;font-size:18px;font-weight:600}
        .afw-tabs{display:flex;gap:18px;border-bottom:1px solid #e5e7eb}
        .afw-tab{border:0;background:none;padding:8px 2px;font-size:12px;font-weight:600;letter-spacing:.04em;color:#6b7280;border-bottom:2px solid transparent;cursor:pointer}
        .afw-tab.on{color:#262056;border-bottom-color:#262056}
        .afw-bd{padding:18px 22px;overflow:auto;display:flex;flex-direction:column;gap:16px}
        .afw-ft{padding:14px 22px;border-top:1px solid #e5e7eb;display:flex;gap:8px;align-items:center;justify-content:flex-end;flex-wrap:wrap}
        .afw-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:10px}
        .afw-tile{display:flex;align-items:center;gap:10px;border:1px solid #e5e7eb;border-radius:8px;padding:12px;background:#fff;cursor:pointer;text-align:left;font-size:14px;font-weight:500;color:#111827}
        .afw-tile:hover{border-color:#262056;background:#f7f7fb}
        .afw-dot{width:28px;height:28px;border-radius:6px;display:grid;place-items:center;color:#fff;font-size:12px;font-weight:700;flex:none}
        .afw-lbl{display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:500}
        .afw-q{display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:500}
        .afw-row{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
        .afw-pill{display:inline-flex;align-items:center;gap:6px;white-space:nowrap;border:1px solid #d1d5db;border-radius:8px;padding:7px 12px;font-size:13px;font-weight:400;background:#fff;color:#111827;cursor:pointer}
        .afw-pill.on{background:#262056;color:#fff;border-color:#262056;font-weight:500}
        .afw-pill.off{opacity:.5;cursor:not-allowed}
        .afw-pill:focus-visible,.afw-tile:focus-visible,.afw-tab:focus-visible{outline:2px solid #262056;outline-offset:2px}
        .afw-dlg input[type=text],.afw-dlg input[type=number],.afw-dlg textarea,.afw-dlg select{padding:9px 11px;border:1px solid #d1d5db;border-radius:8px;font-size:14px;font-weight:400;width:100%;margin:0;background:#fff;color:#111827;box-sizing:border-box;font-family:inherit}
        .afw-dlg input.afw-code{max-width:200px;width:200px;letter-spacing:.2em;text-align:center}
        .afw-btn{border:1px solid #d1d5db;background:#fff;border-radius:8px;padding:9px 14px;font-size:14px;cursor:pointer;font-family:inherit}
        .afw-btn.p{background:#262056;color:#fff;border:0;padding:10px 16px;font-weight:600}
        .afw-btn:disabled{opacity:.5;cursor:not-allowed}
        .afw-err{padding:10px 12px;border-radius:8px;background:#fef2f2;color:#b91c1c;font-size:13px;margin:0}
        .afw-tip{position:relative;display:inline-flex;align-items:center;justify-content:center;width:18px;height:18px;color:inherit;opacity:.75;vertical-align:middle}
        .afw-tip .bubble{display:none;position:absolute;left:22px;top:-6px;z-index:90;width:250px;background:#111827;color:#fff;font-size:12px;line-height:1.45;font-weight:400;padding:8px 10px;border-radius:6px;text-align:left;white-space:normal}
        .afw-tip:hover .bubble,.afw-tip:focus .bubble{display:block}
        .afw-sw{display:flex;align-items:center;gap:10px;font-size:14px;font-weight:500}
        .afw-sw input{width:auto!important;margin:0}
    </style>
@endonce

<div x-data="cbAddFieldWindow(@js($afw), @js($mode))" @afw-open.window="show($event.detail)" @keydown.escape.window="open = false">
    <template x-teleport="body">
        <div class="afw-ov" x-show="open" x-cloak @click.self="open = false">
            <form class="afw-dlg" role="dialog" aria-modal="true" aria-label="Add a field" @submit.prevent="submit()">
                {{-- Step 1: the type grid --}}
                <template x-if="step === 'types'">
                    <div style="display:flex;flex-direction:column;min-height:0">
                        <div class="afw-hd"><h2>Add a new field</h2></div>
                        <div class="afw-bd">
                            <div class="afw-grid">
                                <template x-for="t in types" :key="t.key">
                                    <button type="button" class="afw-tile" @click="pickType(t.key)">
                                        <span class="afw-dot" :style="'background:' + t.color" x-text="t.name.charAt(0)"></span>
                                        <span x-text="t.name"></span>
                                        <span class="afw-tip" tabindex="0" role="img" :aria-label="'About ' + t.name" @click.stop><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="t.about"></span></span>
                                    </button>
                                </template>
                            </div>
                        </div>
                        <div class="afw-ft"><button type="button" class="afw-btn" @click="open = false">Cancel</button></div>
                    </div>
                </template>

                {{-- Step 2: Basic settings and Advanced settings --}}
                <template x-if="step === 'form'">
                    <div style="display:flex;flex-direction:column;min-height:0">
                        <div class="afw-hd">
                            <h2 x-text="(editId ? 'Edit ' : 'Add new ') + typeName + ' field'"></h2>
                            <div class="afw-tabs" role="tablist">
                                <button type="button" role="tab" class="afw-tab" :class="{on: tab === 'basic'}" :aria-selected="tab === 'basic'" @click="tab = 'basic'">BASIC SETTINGS</button>
                                <button type="button" role="tab" class="afw-tab" :class="{on: tab === 'advanced'}" :aria-selected="tab === 'advanced'" @click="tab = 'advanced'">ADVANCED SETTINGS</button>
                            </div>
                        </div>
                        <div class="afw-bd">
                            <div x-show="tab === 'basic'" style="display:flex;flex-direction:column;gap:16px">
                                <label class="afw-lbl">Name<input type="text" x-model="name" maxlength="60" x-ref="nameBox"></label>

                                {{-- Pick list: your own choices, or from one of the contract's lists --}}
                                <template x-if="ty === 'choice'">
                                    <div class="afw-q">Where do the choices come from?
                                        <div class="afw-row">
                                            <button type="button" class="afw-pill" :class="{on: source === 'own'}" :disabled="!!editId" @click="source = 'own'">Your own choices</button>
                                            <button type="button" class="afw-pill" :class="{on: source === 'from'}" :disabled="!!editId" @click="source = 'from'">From a list</button>
                                            <span class="afw-tip" tabindex="0" role="img" aria-label="About the choices"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble">Type the choices yourself, or take them from a list this contract already has.</span></span>
                                        </div>
                                        <div x-show="source === 'own'"><textarea rows="3" x-model="choices" placeholder="One choice on each line"></textarea></div>
                                        <div x-show="source === 'from'" class="afw-row" style="font-weight:400">
                                            <button type="button" class="afw-pill" :class="{on: kind === 'one'}" @click="kind = 'one'">Pick one</button>
                                            <button type="button" class="afw-pill" :class="{on: kind === 'several'}" @click="kind = 'several'">Pick several</button>
                                            <span>from</span>
                                            <template x-for="(l, i) in groupLists" :key="l.card + l.field">
                                                <button type="button" class="afw-pill" :class="{on: listAt === i}" :disabled="!!editId" @click="listAt = i" x-text="l.label"></button>
                                            </template>
                                            <span x-show="!groupLists.length">This contract has no lists yet.</span>
                                        </div>
                                    </div>
                                </template>

                                <template x-if="ty === 'relation'">
                                    <div class="afw-row" style="gap:12px">
                                        <label class="afw-lbl" style="flex:1 1 200px">How it links<select x-model="relKind"><template x-for="(label, key) in cfg.relations" :key="key"><option :value="key" x-text="label"></option></template></select></label>
                                        <label class="afw-lbl" style="flex:1 1 200px">To which field group<select x-model="target"><option value="">Pick one</option><template x-for="n in cfg.libraryNames" :key="n"><option :value="n" x-text="n"></option></template></select></label>
                                    </div>
                                </template>
                                <template x-if="ty === 'component'">
                                    <label class="afw-lbl">Which field group it holds<select x-model="target"><option value="">Pick one</option><template x-for="n in cfg.libraryNames" :key="n"><option :value="n" x-text="n"></option></template></select></label>
                                </template>

                                {{-- Three plain questions --}}
                                <div class="afw-q">What is it about?
                                    <div class="afw-row">
                                        <template x-for="a in cfg.about" :key="a.key">
                                            <span role="button" tabindex="0" class="afw-pill" :class="{on: about === a.key}" @click="setAbout(a.key)" @keydown.enter.prevent="setAbout(a.key)"><span x-text="a.name"></span><span class="afw-tip" tabindex="0" role="img" :aria-label="'About ' + a.name" @click.stop><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="a.tip"></span></span></span>
                                        </template>
                                        <span class="afw-pill off" aria-disabled="true"><span x-text="cfg.aboutLater[0]"></span><span class="afw-tip" tabindex="0" role="img" aria-label="Coming later"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="cfg.aboutLater[1]"></span></span></span>
                                    </div>
                                </div>
                                <div class="afw-q">Who provides it?
                                    <div class="afw-row">
                                        <template x-for="(label, key) in cfg.provides" :key="key">
                                            <span role="button" tabindex="0" class="afw-pill" :class="{on: who === key}" @click="setWho(key)" @keydown.enter.prevent="setWho(key)"><span x-text="label"></span><span class="afw-tip" tabindex="0" role="img" aria-label="About this choice" @click.stop><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="cfg.providesTips[key]"></span></span></span>
                                        </template>
                                    </div>
                                </div>
                                <div class="afw-q">What does it do?
                                    <div class="afw-row">
                                        <template x-for="(label, key) in cfg.names" :key="key">
                                            <span role="button" tabindex="0" class="afw-pill" :class="{on: isUsed(key)}" @click="toggleUse(key)" @keydown.enter.prevent="toggleUse(key)"><span x-text="label"></span><span class="afw-tip" tabindex="0" role="img" aria-label="About this choice" @click.stop><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="cfg.uses[key]"></span></span></span>
                                        </template>
                                        <template x-for="label in cfg.later" :key="label">
                                            <span class="afw-pill off" aria-disabled="true"><span x-text="label"></span><span class="afw-tip" tabindex="0" role="img" :aria-label="'About ' + label"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble">Coming later</span></span></span>
                                        </template>
                                    </div>
                                </div>
                                <label class="afw-lbl" x-show="!editId">Put it in this field group
                                    <select x-model="group"><template x-for="g in cfg.groups" :key="g.id"><option :value="g.id" x-text="g.name"></option></template></select>
                                </label>
                            </div>

                            <div x-show="tab === 'advanced'" style="display:flex;flex-direction:column;gap:16px">
                                <label class="afw-sw"><input type="checkbox" x-model="required"> Required field</label>
                                <label class="afw-sw" x-show="cfg.uniqueTypes.includes(ty)"><input type="checkbox" x-model="unique"> Unique field</label>
                                <label class="afw-sw"><input type="checkbox" x-model="priv"> Private field (staff only)</label>
                                <div class="afw-q" x-show="ty === 'choice'">How it is shown
                                    <div class="afw-row"><template x-for="(label, key) in cfg.displays" :key="key"><button type="button" class="afw-pill" :class="{on: display === key}" @click="display = key" x-text="label"></button></template></div>
                                </div>
                                <template x-if="ty === 'file'">
                                    <div style="display:flex;flex-direction:column;gap:12px">
                                        <div class="afw-q">Accepted files
                                            <div class="afw-row"><template x-for="(label, key) in cfg.fileTypes" :key="key"><label class="afw-sw" style="font-weight:400"><input type="checkbox" :value="key" x-model="fileTypes"> <span x-text="label"></span></label></template></div>
                                        </div>
                                        <div class="afw-q">Largest file
                                            <div class="afw-row"><template x-for="n in cfg.fileSizes" :key="n"><button type="button" class="afw-pill" :class="{on: maxMb === n}" @click="maxMb = n" x-text="n + ' MB'"></button></template></div>
                                        </div>
                                        <label class="afw-sw"><input type="checkbox" x-model="multiple"> More than one file</label>
                                    </div>
                                </template>
                                <label class="afw-lbl" x-show="ty === 'long_text'" style="max-width:240px">Longest answer (characters)<input type="number" min="1" max="5000" x-model.number="maxLength"></label>
                                <label class="afw-sw" x-show="ty === 'component'"><input type="checkbox" x-model="repeatable"> Can be repeated</label>
                            </div>
                            <p class="afw-err" x-show="error" x-text="error" role="alert"></p>
                        </div>
                        <div class="afw-ft">
                            <button type="button" class="afw-btn" x-show="!editId" @click="step = 'types'; error = ''" style="margin-right:auto">Back to field types</button>
                            <label class="afw-lbl" style="flex-direction:row;align-items:center;gap:8px;font-weight:500">Code from your authenticator app<input type="text" class="afw-code" x-model="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" aria-label="Code from your authenticator app"></label>
                            <button type="button" class="afw-btn" @click="open = false">Cancel</button>
                            <button type="submit" class="afw-btn p" :disabled="busy" x-text="editId ? 'Save field' : 'Add field'"></button>
                        </div>
                    </div>
                </template>
            </form>
        </div>
    </template>
</div>

@once
    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    @verbatim
    window.cbAddFieldWindow = function (cfg, mode) {
        const NOT_PICKS = [];
        return {
            cfg: cfg, mode: mode, types: cfg.types, open: false, step: 'types', tab: 'basic', busy: false, error: '',
            ty: 'text', editId: null, keep: null, name: '', group: cfg.card, about: 'contract', who: 'southern_uniforms', uses: ['record'],
            source: 'own', choices: '', kind: 'one', listAt: 0, display: 'dropdown', required: false, unique: false, priv: false,
            fileTypes: ['pdf', 'image'], maxMb: 5, multiple: false, relKind: 'has_one', target: '', repeatable: false, maxLength: 1000, code: '',
            get typeName() { const t = this.types.find(x => x.key === this.ty); return t ? t.name : ''; },
            get groupLists() { return cfg.lists.filter(l => l.card !== this.group); },
            show(detail) {
                detail = detail || {};
                this.error = ''; this.code = ''; this.tab = 'basic'; this.editId = null; this.keep = null; this.busy = false;
                this.name = detail.name || ''; this.group = detail.card || cfg.card || (cfg.groups[0] || {}).id; this.about = detail.about || 'contract';
                this.who = 'southern_uniforms'; this.uses = ['record']; this.source = 'own'; this.choices = ''; this.kind = 'one'; this.listAt = 0; this.display = 'dropdown';
                this.required = false; this.unique = false; this.priv = false; this.fileTypes = ['pdf', 'image']; this.maxMb = 5; this.multiple = false; this.relKind = 'has_one'; this.target = ''; this.repeatable = false; this.maxLength = 1000;
                this.step = 'types'; this.open = true;
                if (detail.about) { this.setAbout(detail.about); }
                if (detail.edit) { this.edit(detail.edit); } else if (detail.type) { this.pickType(detail.type); }
            },
            pickType(key) { this.ty = key; this.step = 'form'; this.$nextTick(() => this.$refs.nameBox && this.$refs.nameBox.focus()); },
            edit(f) {
                this.editId = f.id; this.keep = f; this.ty = f.type; this.name = f.label; this.step = 'form';
                const s = f.settings || {};
                this.required = !!f.required; this.unique = !!f.unique; this.priv = !!f.private; this.who = f.filledBy || 'southern_uniforms';
                this.uses = (f.showsOn || []).length ? this.useKeys(f.showsOn) : ['record'];
                this.about = this.who === 'orderer' ? 'order' : 'contract';
                this.source = f.from ? 'from' : 'own'; this.choices = (f.choices || []).join('\n'); this.kind = s.multiple ? 'several' : 'one'; this.display = s.display || 'dropdown';
                const at = f.from ? this.groupLists.findIndex(l => l.card === f.from.card && l.field === f.from.field) : 0; this.listAt = at < 0 ? 0 : at;
                this.fileTypes = s.types || this.fileTypes; this.maxMb = s.max_mb || 5; this.multiple = !!s.multiple; this.relKind = s.kind || 'has_one'; this.target = s.target || '';
                this.repeatable = !!s.repeatable; this.maxLength = s.max_length || 1000;
            },
            useKeys(shows) { return Object.entries(cfg.showsOn).filter(([k, v]) => v.length && shows.includes(v[0])).map(([k]) => k); },
            isUsed(key) { return key === 'record' ? !this.uses.some(u => u !== 'record') : this.uses.includes(key); },
            toggleUse(key) {
                if (key === 'record') { this.uses = ['record']; if (this.who === 'orderer') { this.who = 'southern_uniforms'; } return; }
                const on = this.uses.filter(u => u !== 'record');
                this.uses = on.includes(key) ? on.filter(u => u !== key) : [...on, key];
                if (!this.uses.length) { this.uses = ['record']; }
            },
            setWho(key) {
                this.who = key;
                // A field the person ordering fills in is asked on the order form: it is switched on for them, never refused.
                if (key === 'orderer' && !this.uses.includes('order_form')) { this.uses = [...this.uses.filter(u => u !== 'record'), 'order_form']; }
            },
            setAbout(key) {
                this.about = key;
                if (this.editId) { return; }
                const find = c => (cfg.groups.find(g => g.component === c) || {}).id;
                const home = key === 'person' ? find('staff_details') : (key === 'site' ? find('sites') : null);
                if (home) { this.group = home; } else if (this.group === find('staff_details') || this.group === find('sites')) { this.group = cfg.card || this.group; }
                if (key === 'order') { this.setWho('orderer'); }
            },
            async submit() {
                this.error = '';
                const name = this.name.trim();
                if (name === '') { this.error = 'Give the field a name.'; this.tab = 'basic'; return; }
                const ty = this.ty;
                const from = ty === 'choice' && this.source === 'from';
                const pick = from ? this.groupLists[this.listAt] : null;
                if (from && !pick) { this.error = 'There is no list to pick from yet.'; return; }
                if (this.code.trim() === '') { this.error = 'Enter a code from your authenticator app to make this change.'; return; }
                let settings = {};
                if (ty === 'choice') { settings = {multiple: from ? this.kind === 'several' : false, display: this.display}; }
                else if (ty === 'file') { settings = {types: this.fileTypes, max_mb: this.maxMb, multiple: this.multiple}; }
                else if (ty === 'relation') { settings = {kind: this.relKind, target: this.target}; }
                else if (ty === 'component') { settings = {target: this.target, repeatable: this.repeatable}; }
                else if (ty === 'long_text') { settings = {max_length: this.maxLength}; }
                const shows = [...new Set(this.uses.flatMap(u => cfg.showsOn[u] || []))];
                const input = {
                    type: ty, label: name, required: this.required, unique: this.unique && cfg.uniqueTypes.includes(ty), private: this.priv,
                    filled_by: this.who, shows_on: shows, settings: settings,
                    mode: ty === 'choice' ? (from ? 'from' : 'type') : 'keep', choices: this.choices, source: pick ? {card: pick.card, field: pick.field} : null,
                };
                this.busy = true;
                let res;
                try {
                    res = this.mode === 'details' ? await this.$wire.addStepField(this.group, input, this.code) : await this.$wire.saveField(this.group, this.editId, input, this.code);
                } catch (e) { res = {ok: false, message: 'That could not be saved. Reload and try again.'}; }
                this.busy = false; this.code = '';
                if (!res.ok) { this.error = res.message; return; }
                this.open = false;
                if (this.mode === 'details') { window.location.reload(); } else { window.dispatchEvent(new CustomEvent('afw-saved', {detail: res})); }
            },
        };
    };
    @endverbatim
    </script>
@endonce
