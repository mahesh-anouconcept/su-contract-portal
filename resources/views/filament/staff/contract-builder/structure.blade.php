{{-- The Structure tab, a Strapi-style builder: this contract's field groups on the left (with the library to add from), the open group's fields on the right.
     Names and labels are data, always shown as text. Every structural change asks for a fresh one-time code, for that change only. --}}
<style>
    .st{color:#111827;font-size:14px}
    .st button{cursor:pointer}
    .st-wrap{display:flex;gap:20px;flex-wrap:wrap;align-items:flex-start}
    .st-left{flex:1 1 250px;max-width:300px;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:12px;display:flex;flex-direction:column;gap:2px}
    .st-h{font-size:11px;font-weight:600;color:#4b5563;letter-spacing:.05em;padding:10px 8px 4px}
    .st-g{display:flex;align-items:center;gap:6px;border-radius:8px;padding:2px 4px 2px 2px;font-size:14px;background:none;color:#111827}
    .st-g:hover{background:#f9fafb}
    .st-g.on{background:#f3f4f6;font-weight:600}
    .st-g.over{box-shadow:inset 0 2px 0 #262056}
    .st-g.drag{opacity:.4}
    .st-gn{flex:1;min-width:0;border:0;background:none;text-align:left;padding:8px 6px;font-size:14px;color:inherit;font-weight:inherit;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .st-gn small{font-size:12px;color:#6b7280;font-weight:400;margin-left:6px}
    .st-ib{border:0;background:none;color:#6b7280;padding:5px;border-radius:6px;display:inline-grid;place-items:center;line-height:0}
    .st-ib:hover:not(:disabled),.st-ib:focus-visible{background:#e5e7eb;color:#111827;outline:0}
    .st-ib:disabled{opacity:.35;cursor:not-allowed}
    .st-ib.on{color:#262056}
    .st-handle{cursor:grab;color:#9ca3af;display:inline-grid;place-items:center;padding:4px 2px;border:0;background:none}
    .st-search{width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid #d1d5db;border-radius:8px;font-size:13px;margin-bottom:6px}
    .st-create{margin-top:8px;border:1px solid #d1d5db;background:#fff;border-radius:8px;padding:9px;font-size:14px;color:#262056;font-weight:600}
    .st-create:disabled{opacity:.5;cursor:not-allowed}
    .st-right{flex:999 1 480px;min-width:0;background:#fff;border:1px solid #e5e7eb;border-radius:12px}
    .st-head{display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid #e5e7eb;gap:10px;flex-wrap:wrap}
    .st-title{font-size:18px;font-weight:600;display:flex;align-items:center;gap:4px}
    .st-pill{font-size:12px;font-weight:400;border:1px solid #d1d5db;border-radius:6px;padding:2px 7px;color:#4b5563;margin-left:6px}
    .st-btns{display:flex;gap:8px;align-items:center}
    .st-btn{border:1px solid #d1d5db;background:#fff;border-radius:8px;padding:8px 12px;font-size:13px;color:#111827}
    .st-btn:disabled{opacity:.5;cursor:not-allowed}
    .st-btn.p{background:#262056;color:#fff;border:0;padding:8px 14px;font-weight:600}
    .st-tip{position:relative;display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border:0;background:none;padding:0;color:#6b7280;vertical-align:middle}
    .st-tip .bubble{display:none;position:absolute;left:24px;top:-4px;z-index:20;width:260px;background:#111827;color:#fff;font-size:12px;line-height:1.45;font-weight:400;padding:8px 10px;border-radius:6px;text-align:left;white-space:normal}
    .st-tip.l .bubble{left:auto;right:24px}
    .st-tip:hover .bubble,.st-tip:focus .bubble{display:block}
    .st-tbl{width:100%;border-collapse:collapse;font-size:14px}
    .st-tbl th{text-align:left;color:#4b5563;font-size:12px;padding:10px;font-weight:600;white-space:nowrap}
    .st-tbl th.c,.st-tbl td.c{text-align:center}
    .st-tbl th:first-child,.st-tbl td:first-child{padding-left:20px}
    .st-tbl th:last-child,.st-tbl td:last-child{padding-right:20px}
    .st-tbl td{padding:8px 10px;color:#374151;border-top:1px solid #f0f0f3;vertical-align:middle}
    .st-tbl tr.over td{box-shadow:inset 0 2px 0 #262056}
    .st-tbl tr.drag{opacity:.4}
    .st-tbl td.name{font-weight:500;color:#111827}
    .st-tbl td.act{text-align:right;white-space:nowrap}
    .st-meta th{border-bottom:1px solid #e5e7eb}
    .st-empty{padding:48px 20px;text-align:center;display:flex;flex-direction:column;align-items:center;gap:14px;color:#374151}
    .st-pill-btn{background:#fff;color:#111827;border:1px solid #d1d5db;border-radius:8px;padding:7px 12px;font-size:13px}
    .st-ov{position:fixed;inset:0;background:rgba(17,24,39,.45);display:flex;align-items:center;justify-content:center;z-index:60;padding:16px}
    .st-dlg{background:#fff;border-radius:14px;width:100%;max-width:460px;padding:22px;box-sizing:border-box;display:flex;flex-direction:column;gap:16px;max-height:92vh;overflow:auto}
    .st-dlg h2{margin:0;font-size:18px;font-weight:600}
    .st-lbl{display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:500}
    .cb .st input.st-in[type=text],.cb .st textarea.st-in{padding:9px 11px;border:1px solid #d1d5db;border-radius:8px;font-size:14px;font-weight:400;width:100%;margin:0;background:#fff;color:#111827;box-sizing:border-box}
    .st-used{background:#f7f7f9;border-radius:8px;padding:10px 12px;font-size:13px;color:#374151}
    .st-foot{display:flex;justify-content:flex-end;gap:8px}
    .st-err{color:#b91c1c;font-size:13px;margin:0}
</style>

<div class="st" x-data="structurePage(@js(['board' => $board, 'contractName' => $contractName, 'stale' => $stale, 'fillUrls' => (object) $fillUrls]))" wire:ignore x-cloak
     @keydown.escape.window="closeAll()" @field-group-controls-changed.window="refresh()" @afw-saved.window="saved($event.detail)">
    <div class="cb-stale" x-show="stale" role="alert"><span x-text="staleText"></span> <button type="button" class="cb-btn" @click="refresh()">Reload</button></div>

    <div class="st-wrap">
        <aside class="st-left" aria-label="Field groups">
            <input type="search" class="st-search" placeholder="Search field groups" aria-label="Search field groups" x-model="search">
            <div class="st-h" x-text="'FIELD GROUPS (' + cards.length + ')'"></div>
            <template x-for="(c, i) in shownCards" :key="c.id">
                <div class="st-g" :class="{on: c.id === sel, over: overGroup === c.id, drag: dragGroup === c.id}" :draggable="canEdit && !search" @dragstart="groupStart($event, c.id)" @dragover.prevent="groupOver(c.id)" @dragend="groupEnd()" @drop.prevent="groupDrop(c.id)">
                    <span class="st-handle" x-show="canEdit && !search" aria-hidden="true"><x-filament::icon icon="heroicon-o-bars-3" style="width:14px;height:14px" /></span>
                    <button type="button" class="st-gn" @click="pick(c.id)" :aria-current="c.id === sel ? 'true' : null"><span x-text="c.name"></span><small x-show="c.control.disabled || c.control.libraryDisabled">Disabled</small></button>
                    <span class="st-tip l" tabindex="0" role="img" aria-label="Locked"><x-filament::icon icon="heroicon-o-lock-closed" style="width:14px;height:14px" /><span class="bubble" x-text="lockTip(c)"></span></span>
                    <button type="button" class="st-ib" :disabled="!canEdit" aria-label="Rename field group" @click="openRenameGroup(c)"><x-filament::icon icon="heroicon-o-pencil-square" style="width:15px;height:15px" /></button>
                    <button type="button" class="st-ib" :disabled="!canEdit || c.locked || c.derived" :aria-label="'Delete ' + c.name" @click="openDeleteGroup(c)"><x-filament::icon icon="heroicon-o-trash" style="width:15px;height:15px" /></button>
                </div>
            </template>
            <div style="padding:8px;color:#6b7280" x-show="!cards.length">No field groups yet.</div>

            <div class="st-h">LIBRARY</div>
            <template x-for="item in shownLibrary" :key="item.ref">
                <div class="st-g">
                    <span class="st-gn" style="cursor:default"><span x-text="item.name"></span><small x-show="item.hint" x-text="item.hint"></small></span>
                    <button type="button" class="st-ib" :disabled="!canEdit || item.disabled" :aria-label="'Add ' + item.name + ' to this contract'" @click="openAddGroup(item)"><x-filament::icon icon="heroicon-o-plus" style="width:15px;height:15px" /></button>
                </div>
            </template>
            <div style="padding:8px;color:#6b7280" x-show="!shownLibrary.length">Every field group is already in this contract.</div>

            <button type="button" class="st-create" :disabled="!canEdit || !canLibrary" @click="openCreateGroup()">+ Create new field group</button>
        </aside>

        <section class="st-right">
            <div class="st-empty" x-show="!cur">
                <b>No field group is open</b>
                <span>Add one from the library, or create a new one.</span>
            </div>
            <template x-if="cur">
                <div>
                    <div class="st-head">
                        <div class="st-title"><span x-text="cur.name"></span>
                            <button type="button" class="st-ib" :disabled="!canEdit" aria-label="Rename field group" @click="openRenameGroup(cur)"><x-filament::icon icon="heroicon-o-pencil-square" style="width:16px;height:16px" /></button>
                            <button type="button" class="st-tip" aria-label="About this field group"><x-filament::icon icon="heroicon-o-information-circle" style="width:18px;height:18px" /><span class="bubble" x-text="cur.about"></span></button>
                            <span class="st-pill" x-show="cur.control.disabled || cur.control.libraryDisabled">Disabled</span>
                        </div>
                        <div class="st-btns">
                            <a style="font-weight:600;text-decoration:none;color:#262056;font-size:13px" x-show="fillUrl" :href="fillUrl">Fill in</a>
                            <button type="button" class="st-btn" :disabled="!canEdit || locked" @click="openAdd()">+ Add another field</button>
                            <button type="button" class="st-btn p" :disabled="!canEdit || !dirty" @click="saveOrder()">Save</button>
                        </div>
                    </div>

                    <div style="overflow-x:auto">
                        <table class="st-tbl st-meta" aria-label="Field group settings">
                            <thead><tr>
                                <th>Created by</th>
                                <th class="c">Locked <span class="st-tip" tabindex="0" role="img" aria-label="About Locked"><x-filament::icon icon="heroicon-o-information-circle" style="width:16px;height:16px" /><span class="bubble">Every field group is locked. Each change to it asks for a fresh code from your authenticator app, for that change only.</span></span></th>
                                <th class="c">Enabled <span class="st-tip" tabindex="0" role="img" aria-label="About Enabled"><x-filament::icon icon="heroicon-o-information-circle" style="width:16px;height:16px" /><span class="bubble">A disabled field group is not offered to new contracts. Contracts that already use it keep working.</span></span></th>
                                <th class="c">Required <span class="st-tip l" tabindex="0" role="img" aria-label="About Required"><x-filament::icon icon="heroicon-o-information-circle" style="width:16px;height:16px" /><span class="bubble">A required field group must be in every contract. Switch it off only where the portal has a safe default without it.</span></span></th>
                            </tr></thead>
                            <tbody><tr>
                                <td x-text="madeText()"></td>
                                <td class="c"><span class="st-ib on" role="img" :aria-label="lockTip(cur)"><x-filament::icon icon="heroicon-o-lock-closed" style="width:16px;height:16px" /></span></td>
                                <td class="c">
                                    <button type="button" class="st-ib" :class="{on: !cur.control.disabled}" :disabled="!cur.control.can" :aria-pressed="!cur.control.disabled" :aria-label="cur.control.disabled ? 'Enable this field group' : 'Disable this field group'" @click="control('disable', !cur.control.disabled)"><x-filament::icon icon="heroicon-o-check-circle" style="width:18px;height:18px" /></button>
                                </td>
                                <td class="c">
                                    <template x-if="cur.control.required !== null">
                                        <span style="display:inline-flex;align-items:center;gap:2px">
                                            <button type="button" class="st-ib" :class="{on: cur.control.required}" :disabled="!cur.control.can || !!cur.control.requiredWhy" :aria-pressed="cur.control.required" :aria-label="cur.control.required ? 'Make this field group optional' : 'Make this field group required'" @click="control('required', !cur.control.required)"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 4v16M5 8l14 8M19 8L5 16"/></svg></button>
                                            <button type="button" class="st-tip l" x-show="cur.control.requiredWhy" aria-label="Why this can’t be changed"><x-filament::icon icon="heroicon-o-information-circle" style="width:16px;height:16px" /><span class="bubble" x-text="cur.control.requiredWhy"></span></button>
                                        </span>
                                    </template>
                                    <span x-show="cur.control.required === null" style="color:#9ca3af">–</span>
                                </td>
                            </tr></tbody>
                        </table>
                    </div>

                    <div class="st-empty" x-show="!fields.length">
                        <b>Add your first field to this field group</b>
                        <button type="button" class="st-btn p" :disabled="!canEdit || locked" @click="openAdd()">Add new field</button>
                    </div>

                    <div style="overflow-x:auto" x-show="fields.length">
                        <table class="st-tbl" aria-label="Fields">
                            <thead><tr>
                                <th style="width:28px"><span class="sr-only">Move</span></th>
                                <th>Name</th>
                                <th>Type</th>
                                <th class="c">Required <span class="st-tip" tabindex="0" role="img" aria-label="About Required"><x-filament::icon icon="heroicon-o-information-circle" style="width:16px;height:16px" /><span class="bubble">A required field must be filled in. Some built-in fields are always required.</span></span></th>
                                <th class="c">Shown <span class="st-tip" tabindex="0" role="img" aria-label="About Shown"><x-filament::icon icon="heroicon-o-information-circle" style="width:16px;height:16px" /><span class="bubble">A hidden built-in field is not asked, not checked and not shown. Fields you added are removed, not hidden.</span></span></th>
                                <th class="act">Edit</th>
                            </tr></thead>
                            <tbody>
                                <template x-for="f in fields" :key="f.id">
                                    <tr :class="{over: overField === f.id, drag: dragField === f.id}" :draggable="canEdit && !locked" @dragstart="fieldStart($event, f.id)" @dragover.prevent="fieldOver(f.id)" @dragend="fieldEnd()" @drop.prevent="fieldDrop(f.id)">
                                        <td><span class="st-handle" x-show="canEdit && !locked" aria-hidden="true"><x-filament::icon icon="heroicon-o-bars-3" style="width:14px;height:14px" /></span></td>
                                        <td class="name" :style="f.hidden ? 'opacity:.55' : ''"><span x-text="f.label"></span>
                                            <button type="button" class="st-tip" :aria-label="'Where ' + f.label + ' is used'"><x-filament::icon icon="heroicon-o-information-circle" style="width:16px;height:16px" /><span class="bubble" x-text="usedText(f)"></span></button>
                                        </td>
                                        <td x-text="typeText(f)"></td>
                                        <td class="c">
                                            <button type="button" class="st-ib" :class="{on: f.required}" :disabled="!!offWhy('require', f)" :aria-pressed="f.required" :aria-label="(f.required ? 'Make ' : 'Make ') + f.label + (f.required ? ' optional' : ' required')" @click="toggle(f, 'required')"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 4v16M5 8l14 8M19 8L5 16"/></svg></button>
                                            <button type="button" class="st-tip l" x-show="offWhy('require', f) && f.engine" :aria-label="'Why ' + f.label + ' can’t be changed'"><x-filament::icon icon="heroicon-o-information-circle" style="width:16px;height:16px" /><span class="bubble" x-text="offWhy('require', f)"></span></button>
                                        </td>
                                        <td class="c">
                                            <template x-if="f.engine">
                                                <span style="display:inline-flex;align-items:center;gap:2px">
                                                    <button type="button" class="st-ib" :class="{on: !f.hidden}" :disabled="!!offWhy('hide', f)" :aria-pressed="!f.hidden" :aria-label="(f.hidden ? 'Show ' : 'Hide ') + f.label" @click="toggle(f, 'hidden')">
                                                        <x-filament::icon x-show="!f.hidden" icon="heroicon-o-eye" style="width:16px;height:16px" /><x-filament::icon x-show="f.hidden" icon="heroicon-o-eye-slash" style="width:16px;height:16px" />
                                                    </button>
                                                    <button type="button" class="st-tip l" x-show="offWhy('hide', f)" :aria-label="'Why ' + f.label + ' can’t be hidden'"><x-filament::icon icon="heroicon-o-information-circle" style="width:16px;height:16px" /><span class="bubble" x-text="offWhy('hide', f)"></span></button>
                                                </span>
                                            </template>
                                            <span x-show="!f.engine" style="color:#9ca3af">–</span>
                                        </td>
                                        <td class="act">
                                            <button type="button" class="st-ib" :disabled="!canEdit || locked" :aria-label="'Edit ' + f.label" @click="openEdit(f)"><x-filament::icon icon="heroicon-o-pencil-square" style="width:16px;height:16px" /></button>
                                            <button type="button" class="st-ib" :disabled="!canEdit || locked || f.engine" :aria-label="'Delete ' + f.label" @click="openDelete(f)"><x-filament::icon icon="heroicon-o-trash" style="width:16px;height:16px" /></button>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </div>
            </template>
        </section>
    </div>

    {{-- One small window for every action that is just a name and a code, or only a code --}}
    <div class="st-ov" x-show="dlg.open" x-cloak @click.self="cancelDialog()">
        <form class="st-dlg" role="dialog" aria-modal="true" :aria-label="dlg.title" @submit.prevent="runDialog()">
            <h2 x-text="dlg.title"></h2>
            <div class="st-used" x-show="dlg.body" x-text="dlg.body"></div>
            <template x-for="inp in dlg.inputs" :key="inp.key">
                <label class="st-lbl"><span x-text="inp.label"></span>
                    <textarea class="st-in" rows="3" x-show="inp.area" x-model="inp.value" :maxlength="inp.max"></textarea>
                    <input type="text" class="st-in" x-show="!inp.area" x-model="inp.value" :maxlength="inp.max">
                </label>
            </template>
            <label class="st-lbl">Code from your authenticator app
                <input type="text" class="st-in" x-model="dlg.code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" x-ref="dlgCode" style="max-width:200px;letter-spacing:.2em;text-align:center">
            </label>
            <p class="st-err" x-show="dlg.error" x-text="dlg.error" role="alert"></p>
            <div class="st-foot"><button type="button" class="st-btn" style="padding:9px 14px;font-size:14px" @click="cancelDialog()">Cancel</button><button type="submit" class="st-btn p" style="padding:9px 16px;font-size:14px" :disabled="busy" x-text="dlg.confirm"></button></div>
        </form>
    </div>

    @include('filament.staff.contract-builder.add-field-window', ['afw' => $afw, 'mode' => 'structure'])

    <div class="cb-toast" :class="{bad: toastBad}" x-show="toastText !== ''" x-cloak role="status" x-text="toastText"></div>
</div>

<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
@verbatim
window.structurePage = function (cfg) {
    const TYPE_NAMES = {text: 'Text', long_text: 'Long text', number: 'Number', money: 'Money', date: 'Date', yes_no: 'Yes or no', file: 'File upload', email: 'Email', phone: 'Phone', colour: 'Colour', relation: 'Relation', component: 'Component'};
    const USED = {record: 'Kept on record: nothing else uses it yet.', order: 'Asked on the order form.', invoice: 'Printed on the invoice.', label: 'Printed on the delivery label.'};
    const move = (list, from, to) => { const out = list.slice(); const [item] = out.splice(out.indexOf(from), 1); out.splice(out.indexOf(to), 0, item); return out; };
    return {
        cards: [], library: [], canEdit: false, canLibrary: false, sel: null, busy: false, stale: false, staleText: cfg.stale, toastText: '', toastBad: false, _t: null, search: '',
        groupOrder: null, fieldOrder: null, dragGroup: null, overGroup: null, dragField: null, overField: null,
        dlg: {open: false, title: '', body: '', inputs: [], confirm: 'Confirm', code: '', error: '', run: null, done: null},

        init() {
            this.load(cfg.board);
            const want = new URLSearchParams(window.location.search).get('group');
            this.sel = (this.cards.find(c => c.id === want) || this.cards[0] || {}).id || null;
        },
        load(board) {
            this.cards = board.cards; this.library = board.library; this.canEdit = board.canEdit; this.canLibrary = !!board.canLibrary;
            this.groupOrder = null; this.fieldOrder = null;
            if (!this.cards.find(c => c.id === this.sel)) { this.sel = (this.cards[0] || {}).id || null; }
        },
        get cur() { return this.shownAll.find(c => c.id === this.sel) || null; },
        // The cards in the order on screen: a drag that is not saved yet shows at once.
        get shownAll() { return this.groupOrder ? this.groupOrder.map(id => this.cards.find(c => c.id === id)).filter(Boolean) : this.cards; },
        get shownCards() { const q = this.search.trim().toLowerCase(); return q === '' ? this.shownAll : this.shownAll.filter(c => c.name.toLowerCase().includes(q)); },
        get shownLibrary() { const q = this.search.trim().toLowerCase(); return this.library.filter(l => !l.used && !l.required && (q === '' || l.name.toLowerCase().includes(q))); },
        get fields() {
            if (!this.cur) { return []; }
            return this.fieldOrder && this.fieldOrder.card === this.cur.id ? this.fieldOrder.ids.map(id => this.cur.fields.find(f => f.id === id)).filter(Boolean) : this.cur.fields;
        },
        get dirty() { return this.groupOrder !== null || this.fieldOrder !== null; },
        get fillUrl() { return (this.cur && cfg.fillUrls[this.cur.component]) || ''; },
        get locked() { const k = this.cur && this.cur.control; return !!k && k.groupLocked && !k.lockedByMe; },
        card(id) { return this.cards.find(c => c.id === id); },
        pick(id) { this.sel = id; const u = new URL(window.location.href); u.searchParams.set('group', id); window.history.replaceState({}, '', u); },
        lockTip(c) {
            const by = c.control.lockedBy;
            return by ? 'Locked by ' + by + '. Only they can change it. Each change asks for a fresh one-time code.' : 'Locked. Each change to this field group asks for a fresh one-time code, for that change only.';
        },
        offWhy(action, f) {
            if (!this.canEdit) { return 'You can’t change this contract.'; }
            if (this.locked) { const by = this.cur.control.lockedBy; return 'This field group is locked' + (by ? ' by ' + by : '') + '. Only the person who locked it can change it.'; }
            if (action === 'hide') { return f.hideWhy || ''; }
            if (action === 'require') { return f.requireWhy || (f.hidden ? 'Show the field first. A hidden field can’t be required.' : ''); }
            return '';
        },
        madeText() {
            const k = this.cur.control;
            if (k.withContract) { return 'Created with the contract' + (k.createdOn ? ' on ' + k.createdOn : ''); }
            return (k.createdBy || 'Created') + (k.createdOn ? ' on ' + k.createdOn : '');
        },
        typeText(f) {
            if (f.list) { return 'List'; }
            if (f.type === 'choice') {
                const base = (f.settings && f.settings.multiple) ? 'Pick several' : 'Pick one';
                if (f.from) { const src = this.card(f.from.card); const sf = src && src.fields.find(x => x.id === f.from.field); return base + ' from ' + (sf ? sf.label : 'a list'); }
                return 'Your own choices';
            }
            return TYPE_NAMES[f.type] || f.type;
        },
        usedText(f) {
            if (f.engine) { const l = (f.links || []).join('; '); return l ? 'Where it is used: ' + l.charAt(0).toUpperCase() + l.slice(1) + '.' : 'Where it is used: shown on Details.'; }
            const s = f.showsOn || [];
            const what = s.includes('order_form') ? USED.order : (s.includes('invoice') ? USED.invoice : (s.includes('packing_slip') ? USED.label : USED.record));
            return 'Where it is used: ' + what.charAt(0).toLowerCase() + what.slice(1);
        },

        toast(text, bad = false) { if (!text) { return; } this.toastText = text; this.toastBad = bad; clearTimeout(this._t); this._t = setTimeout(() => this.toastText = '', 2800); },
        async call(method, args) {
            this.busy = true; let res;
            try { res = await this.$wire[method](...args); } catch (e) { res = {ok: false, message: 'That could not be saved. Reload and try again.', board: null}; }
            this.busy = false;
            if (res.board) { this.load(res.board); }
            this.stale = !res.ok && (res.message || '').startsWith('Someone else changed');
            return res;
        },
        async refresh() { const res = await this.call('reload', []); if (res.ok) { this.stale = false; } },
        saved(res) { if (res.board) { this.load(res.board); } this.toast(res.message); },
        closeAll() { this.cancelDialog(); },
        cancelDialog() { if (this.dlg.open) { this.dlg.open = false; this.dlg.done && this.dlg.done(false); } },
        control(control, on) { this.$wire.mountAction('controlGroup', {group: this.cur.id, control: control, on: on}); },

        // ---- the one-time code window: a name or two (optional) and the code, for one change ----
        ask(title, confirm, run, opts = {}) {
            return new Promise(resolve => {
                this.dlg = {open: true, title: title, body: opts.body || '', inputs: opts.inputs || [], confirm: confirm, code: '', error: '', run: run, done: resolve};
                this.$nextTick(() => (this.$refs.dlgCode || {}).focus && this.$refs.dlgCode.focus());
            });
        },
        async runDialog() {
            const d = this.dlg; if (d.code.trim() === '') { d.error = 'Enter a code from your authenticator app to make this change.'; return; }
            const values = Object.fromEntries(d.inputs.map(i => [i.key, i.value]));
            const res = await d.run(values, d.code);
            d.code = '';
            if (!res.ok) { d.error = res.message; return; }
            d.open = false; this.toast(res.message); d.done(true);
        },

        // ---- field groups ----
        openRenameGroup(c) { this.ask('Rename field group', 'Save', (v, code) => this.call('renameCard', [c.id, v.name, code]), {inputs: [{key: 'name', label: 'Name', value: c.name, max: 60}]}); },
        openDeleteGroup(c) { this.ask('Delete this field group?', 'Delete', (v, code) => this.call('removeCard', [c.id, code]), {body: c.name + ' is taken off this contract, with its fields.'}); },
        openAddGroup(item) { this.ask('Add to this contract', 'Add', async (v, code) => { const before = this.cards.map(c => c.id); const res = await this.call('addComponent', [item.ref, code]); const added = this.cards.find(c => !before.includes(c.id)); if (res.ok && added) { this.pick(added.id); } return res; }, {body: item.name}); },
        openCreateGroup() { this.ask('Create new field group', 'Create', async (v, code) => { const res = await this.call('createGroup', [v.name, code]); if (res.ok && res.added) { this.pick(res.added); } return res; }, {inputs: [{key: 'name', label: 'Name', value: '', max: 60}]}); },

        // ---- fields ----
        openAdd() { window.dispatchEvent(new CustomEvent('afw-open', {detail: {card: this.cur.id}})); },
        openEdit(f) {
            if (!f.engine) { window.dispatchEvent(new CustomEvent('afw-open', {detail: {card: this.cur.id, edit: f}})); return; }
            // A built-in field: its name and help tip. Its type never changes.
            this.ask('Edit field', 'Save', (v, code) => this.call('saveField', [this.cur.id, f.id, {label: v.name, tip: v.tip}, code]), {inputs: [{key: 'name', label: 'Name', value: f.label, max: 60}, {key: 'tip', label: 'Help tip', value: f.tip || '', max: 200, area: true}]});
        },
        openDelete(f) { this.ask('Delete this field?', 'Delete', (v, code) => this.call('removeField', [this.cur.id, f.id, code]), {body: f.label}); },
        toggle(f, what) {
            const label = what === 'hidden' ? (f.hidden ? 'Show ' : 'Hide ') + f.label : (f.required ? 'Make ' + f.label + ' optional' : 'Make ' + f.label + ' required');
            const input = what === 'hidden' ? {hidden: !f.hidden} : {label: f.label, required: !f.required};
            this.ask(label, 'Confirm', (v, code) => this.call('saveField', [this.cur.id, f.id, input, code]));
        },

        // ---- drag to reorder: shown at once, saved with Save (one code for each order) ----
        groupStart(e, id) { if (!this.canEdit || this.search) { e.preventDefault(); return; } this.dragGroup = id; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', id); },
        groupOver(id) { if (this.dragGroup !== null) { this.overGroup = id; } },
        groupEnd() { this.dragGroup = null; this.overGroup = null; },
        groupDrop(id) { const from = this.dragGroup; this.groupEnd(); if (from !== null && from !== id) { this.groupOrder = move(this.shownAll.map(c => c.id), from, id); } },
        fieldStart(e, id) { if (!this.canEdit || this.locked) { e.preventDefault(); return; } this.dragField = id; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', id); },
        fieldOver(id) { if (this.dragField !== null) { this.overField = id; } },
        fieldEnd() { this.dragField = null; this.overField = null; },
        fieldDrop(id) { const from = this.dragField; this.fieldEnd(); if (from !== null && from !== id) { this.fieldOrder = {card: this.cur.id, ids: move(this.fields.map(f => f.id), from, id)}; } },
        async saveOrder() {
            if (this.groupOrder) { const ids = this.groupOrder; if (!(await this.ask('Save the new order of the field groups', 'Save', (v, code) => this.call('reorder', [ids, code])))) { return; } }
            if (this.fieldOrder) { const o = this.fieldOrder; await this.ask('Save the new order of the fields', 'Save', (v, code) => this.call('reorderFields', [o.card, o.ids, code])); }
        },
    };
};
@endverbatim
</script>
