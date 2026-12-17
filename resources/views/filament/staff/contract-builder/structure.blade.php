{{-- The Structure tab, as the agreed mock: the contract's field groups on the left, the open group's fields on the right. Names and labels are data, always shown as text. --}}
<style>
    .st{color:#111827;font-size:14px}
    .st button{cursor:pointer}
    .st-wrap{display:flex;gap:20px;flex-wrap:wrap;align-items:flex-start}
    .st-left{flex:1 1 240px;max-width:280px;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:12px;display:flex;flex-direction:column;gap:2px}
    .st-h{font-size:11px;font-weight:600;color:#4b5563;letter-spacing:.05em;padding:6px 8px}
    .st-g{display:flex;justify-content:space-between;align-items:center;gap:8px;border:0;border-radius:8px;padding:9px 10px;font-size:14px;text-align:left;background:none;color:#111827;width:100%}
    .st-g:hover{background:#f9fafb}
    .st-g.on{background:#f3f4f6;font-weight:600}
    .st-g small{font-size:12px;color:#6b7280;font-weight:400;margin-left:6px}
    .st-create{margin-top:8px;border:1px dashed #9ca3af;background:#fff;border-radius:8px;padding:9px;font-size:14px;color:#262056;font-weight:600}
    .st-right{flex:999 1 480px;min-width:0;background:#fff;border:1px solid #e5e7eb;border-radius:12px}
    .st-head{display:flex;justify-content:space-between;align-items:center;padding:16px 20px;border-bottom:1px solid #e5e7eb;gap:10px;flex-wrap:wrap}
    .st-title{font-size:18px;font-weight:600}
    .st-title .st-pill{font-size:12px;font-weight:400;border:1px solid #d1d5db;border-radius:6px;padding:2px 7px;color:#4b5563;margin-left:6px;vertical-align:middle}
    .st-btns{display:flex;gap:8px}
    .st-btn{border:1px solid #d1d5db;background:#fff;border-radius:8px;padding:8px 12px;font-size:13px;color:#111827}
    .st-btn:disabled{opacity:.5;cursor:not-allowed}
    .st-btn.p{background:#262056;color:#fff;border:0;padding:8px 14px;font-weight:600}
    .st-ctl{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:10px 20px;border-bottom:1px solid #e5e7eb;font-size:13px;color:#374151}
    .st-ctl .made{margin-right:auto}
    .st-tip{position:relative;display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border:0;background:none;padding:0;color:#6b7280;vertical-align:middle}
    .st-tip .bubble{display:none;position:absolute;left:24px;top:-4px;z-index:20;width:260px;background:#111827;color:#fff;font-size:12px;line-height:1.45;font-weight:400;padding:8px 10px;border-radius:6px;text-align:left}
    .st-tip.l .bubble{left:auto;right:24px;white-space:normal;text-align:left}
    .st-tip:hover .bubble,.st-tip:focus .bubble{display:block}
    .st-tbl{width:100%;border-collapse:collapse;font-size:14px}
    .st-tbl th{text-align:left;color:#4b5563;font-size:12px;padding:10px;font-weight:600}
    .st-tbl th:first-child,.st-tbl td:first-child{padding-left:20px}
    .st-tbl th:last-child,.st-tbl td:last-child{padding-right:20px}
    .st-tbl td{padding:11px 10px;color:#374151;border-top:1px solid #f0f0f3;vertical-align:top}
    .st-tbl td:first-child{font-weight:500;color:#111827}
    .st-tbl td.act{text-align:right;color:#262056;font-size:13px;white-space:nowrap}
    .st-a{border:0;background:none;padding:0;color:#262056;font-size:13px}
    .st-a:disabled{color:#9ca3af;cursor:not-allowed}
    .st-pill-btn{background:#fff;color:#111827;border:1px solid #d1d5db;border-radius:8px;padding:7px 12px;font-size:13px}
    .st-pill-btn.on{background:#262056;color:#fff;border-color:#262056;font-weight:500}
    .st-pill-btn:disabled{opacity:.5;cursor:not-allowed}
    .st-ov{position:fixed;inset:0;background:rgba(17,24,39,.45);display:flex;align-items:center;justify-content:center;z-index:60;padding:16px}
    .st-dlg{background:#fff;border-radius:14px;width:100%;max-width:640px;padding:22px;box-sizing:border-box;display:flex;flex-direction:column;gap:16px;max-height:92vh;overflow:auto}
    .st-dlg h2{margin:0;font-size:18px;font-weight:600}
    .st-lbl{display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:500}
    .cb .st input.st-in[type=text],.cb .st textarea.st-in{padding:9px 11px;border:1px solid #d1d5db;border-radius:8px;font-size:14px;font-weight:400;width:100%;margin:0;background:#fff;color:#111827}
    .st-used{background:#f7f7f9;border-radius:8px;padding:10px 12px;font-size:13px;color:#374151}
    .st-foot{display:flex;justify-content:flex-end;gap:8px}
    .st-err{color:#b91c1c;font-size:13px;margin:0}
</style>

<div class="st" x-data="structurePage(@js(['board' => $board, 'contractName' => $contractName, 'stale' => $stale, 'fillUrls' => (object) $fillUrls, 'typePills' => \App\ContractEngine\Components\FieldUse::TYPE_PILLS, 'provides' => \App\Enums\FieldFilledBy::options(), 'providesTips' => \App\Enums\FieldFilledBy::tips()]))" wire:ignore x-cloak
     @keydown.escape.window="closeAll()" @field-group-controls-changed.window="refresh()">
    <div class="cb-stale" x-show="stale" role="alert"><span x-text="staleText"></span> <button type="button" class="cb-btn" @click="refresh()">Reload</button></div>

    <div class="st-wrap">
        <div class="st-left">
            <div class="st-h">FIELD GROUPS</div>
            <template x-for="c in cards" :key="c.id">
                <button type="button" class="st-g" :class="{on: c.id === sel}" @click="pick(c.id)">
                    <span><span x-text="c.name"></span><small x-show="c.control.disabled || c.control.libraryDisabled">Disabled</small></span>
                    <svg x-show="c.component !== null || c.control.groupLocked" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#6b7280" stroke-width="2" role="img" :aria-label="c.control.groupLocked ? 'Locked' : 'Built in'"><rect x="5" y="11" width="14" height="10" rx="2"></rect><path d="M8 11V7a4 4 0 0 1 8 0v4"></path></svg>
                </button>
            </template>
            <button type="button" class="st-create" :disabled="!canEdit" @click="openCreate()">+ Create field group</button>
        </div>

        <div class="st-right" x-show="cur">
            <template x-if="cur">
                <div>
                    <div class="st-head">
                        <div class="st-title"><span x-text="cur.name"></span>
                            <button type="button" class="st-tip" aria-label="About this field group"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="cur.about"></span></button>
                            <span class="st-pill" x-show="cur.control.disabled || cur.control.libraryDisabled">Disabled</span>
                        </div>
                        <div class="st-btns" style="align-items:center">
                            <a class="st-a" style="font-weight:600;text-decoration:none;margin-right:4px" x-show="fillUrl" :href="fillUrl">Fill in</a>
                            <button type="button" class="st-btn" :disabled="!!offWhy('renameGroup')" @click="openRenameGroup()">Rename</button>
                            <button type="button" class="st-tip" x-show="offWhy('renameGroup')" aria-label="Why this is greyed out"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="offWhy('renameGroup')"></span></button>
                            <button type="button" class="st-btn p" :disabled="!canEdit || locked" @click="openAdd()">+ Add another field</button>
                        </div>
                    </div>

                    <div class="st-ctl" x-show="cur.control.can" aria-label="Field group controls">
                        <span class="made" x-text="madeText()"></span>
                        <button type="button" class="st-btn" @click="control('lock', !cur.control.groupLocked)" x-text="cur.control.groupLocked ? 'Unlock' : 'Lock'"></button>
                        <button type="button" class="st-btn" @click="control('disable', !cur.control.disabled)" x-text="cur.control.disabled ? 'Enable' : 'Disable'"></button>
                        <template x-if="cur.control.required !== null">
                            <span style="display:inline-flex;align-items:center;gap:4px">
                                <button type="button" class="st-btn" :disabled="!!cur.control.requiredWhy" @click="control('required', !cur.control.required)" x-text="cur.control.required ? 'Required: on' : 'Required: off'"></button>
                                <button type="button" class="st-tip" x-show="cur.control.requiredWhy" aria-label="Why this can’t be changed"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="cur.control.requiredWhy"></span></button>
                            </span>
                        </template>
                    </div>

                    <div style="overflow-x:auto">
                        <table class="st-tbl">
                            <thead><tr><th>Name</th><th>Type</th><th>Where it is used</th><th></th></tr></thead>
                            <tbody>
                                <template x-for="f in cur.fields" :key="f.id">
                                    <tr>
                                        <td :style="f.hidden ? 'opacity:.55' : ''"><span x-text="f.label"></span><span x-show="f.hidden" style="font-weight:400;color:#6b7280"> (hidden)</span></td>
                                        <td x-text="typeText(f)"></td>
                                        <td x-text="usedText(f)"></td>
                                        <td class="act">
                                            <template x-if="f.own">
                                                <span><button type="button" class="st-a" :disabled="!canEdit || locked" @click="openEdit(f)">Edit</button> · <button type="button" class="st-a" :disabled="!canEdit || locked" @click="openDelete(f)">Delete</button></span>
                                            </template>
                                            <template x-if="!f.own">
                                                <span><button type="button" class="st-a" :disabled="!!offWhy('rename', f)" @click="openRename(f)">Rename</button><button type="button" class="st-tip l" x-show="offWhy('rename', f)" aria-label="Why this is greyed out"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="offWhy('rename', f)"></span></button> · <button type="button" class="st-a" :disabled="!!offWhy('hide', f)" @click="toggle(f, 'hidden')" x-text="f.hidden ? 'Show' : 'Hide'"></button><button type="button" class="st-tip l" x-show="offWhy('hide', f)" aria-label="Why this is greyed out"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="offWhy('hide', f)"></span></button> · <button type="button" class="st-a" :disabled="!!offWhy('require', f)" @click="toggle(f, 'required')" x-text="f.required ? 'Optional' : 'Require'"></button><button type="button" class="st-tip l" x-show="offWhy('require', f)" aria-label="Why this is greyed out"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="offWhy('require', f)"></span></button></span>
                                            </template>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </div>
            </template>
        </div>
    </div>

    {{-- Add a field to <group> (and Edit) --}}
    <div class="st-ov" x-show="add.open" x-cloak @click.self="add.open = false">
        <form class="st-dlg" role="dialog" aria-modal="true" aria-label="Add a field" @submit.prevent="save()">
            <h2 x-text="(add.id ? 'Edit a field in ' : 'Add a field to ') + (cur ? cur.name : '')"></h2>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <template x-for="t in typePills" :key="t.name">
                    <span class="st-pill-btn" role="button" tabindex="0" style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;white-space:nowrap" :class="{on: add.ty === t.name}" :style="(!!add.id && add.ty !== t.name) ? 'opacity:.5;cursor:not-allowed' : ''" @click="if (!add.id || add.ty === t.name) { add.ty = t.name; touch(); }"><span x-text="t.name"></span><span class="st-tip" tabindex="0" role="img" aria-label="About this choice" style="color:inherit"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="t.tip"></span></span></span>
                </template>
            </div>
            <label class="st-lbl">Name<input type="text" class="st-in" x-model="add.name" maxlength="60" x-ref="addName"></label>
            <div x-show="add.ty === OWN" class="st-lbl">Choices (one per line)<textarea class="st-in" rows="3" x-model="add.choices"></textarea></div>
            <div x-show="add.ty === FROM" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-size:14px">
                <template x-for="k in ['Pick one', 'Pick several']" :key="k"><button type="button" class="st-pill-btn" :class="{on: add.kind === k}" @click="add.kind = k" x-text="k"></button></template>
                <span>from</span>
                <template x-for="(l, i) in lists" :key="i"><button type="button" class="st-pill-btn" :class="{on: add.list === i}" @click="add.list = i" x-text="l.label"></button></template>
                <span x-show="!lists.length" style="color:#6b7280">No lists in this contract yet</span>
            </div>
            <div class="st-lbl">What does this field do?
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                    <template x-for="d in doesList" :key="d.key"><button type="button" class="st-pill-btn" :class="{on: add.does === d.key}" @click="add.does = d.key; if (d.key !== 'order' && add.who === 'orderer') { add.who = 'southern_uniforms'; } touch()" x-text="d.label"></button></template>
                    <span style="display:inline-flex;align-items:center;gap:2px;white-space:nowrap"><span class="st-pill-btn" style="opacity:.5;cursor:not-allowed">Only for certain products</span>
                    <button type="button" class="st-tip" aria-label="Coming later"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble">Coming later: a field that is asked only when an order has certain products.</span></button></span>
                </div>
            </div>
            <div class="st-lbl">Who provides it?
                <div style="display:flex;gap:6px;flex-wrap:wrap">
                    <template x-for="w in whoList" :key="w.key"><span class="st-pill-btn" role="button" tabindex="0" style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;white-space:nowrap" :class="{on: add.who === w.key}" :style="(w.key === 'orderer' && add.does !== 'order') ? 'opacity:.5;cursor:not-allowed' : ''" :aria-disabled="w.key === 'orderer' && add.does !== 'order'" @click="if (!(w.key === 'orderer' && add.does !== 'order')) { add.who = w.key; }"><span x-text="w.label"></span><span class="st-tip" tabindex="0" role="img" aria-label="About this choice" style="color:inherit"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="bubble" x-text="(w.key === 'orderer' && add.does !== 'order') ? 'Only for fields asked on the order form' : w.tip"></span></span></span></template>
                </div>
            </div>
            <div class="st-used">Where it is used: <span x-text="usedLine()"></span></div>
            <p class="st-err" x-show="add.error" x-text="add.error" role="alert"></p>
            <div class="st-foot"><button type="button" class="st-btn" style="padding:9px 14px;font-size:14px" @click="add.open = false">Cancel</button><button type="submit" class="st-btn p" style="padding:9px 16px;font-size:14px" :disabled="busy" x-text="add.id ? 'Save field' : 'Add field'"></button></div>
        </form>
    </div>

    {{-- Rename a built-in field --}}
    <div class="st-ov" x-show="ren.open" x-cloak @click.self="ren.open = false">
        <form class="st-dlg" style="max-width:440px" role="dialog" aria-modal="true" aria-label="Rename" @submit.prevent="saveRename()">
            <h2 x-text="ren.group ? 'Rename field group' : 'Rename field'"></h2>
            <label class="st-lbl">Name<input type="text" class="st-in" x-model="ren.name" maxlength="60"></label>
            <p class="st-err" x-show="ren.error" x-text="ren.error" role="alert"></p>
            <div class="st-foot"><button type="button" class="st-btn" style="padding:9px 14px;font-size:14px" @click="ren.open = false">Cancel</button><button type="submit" class="st-btn p" style="padding:9px 16px;font-size:14px" :disabled="busy">Save</button></div>
        </form>
    </div>

    {{-- Delete one of your own fields --}}
    <div class="st-ov" x-show="del.open" x-cloak @click.self="del.open = false">
        <div class="st-dlg" style="max-width:440px" role="dialog" aria-modal="true" aria-label="Delete field">
            <h2>Delete this field?</h2>
            <div class="st-used" x-text="del.label"></div>
            <p class="st-err" x-show="del.error" x-text="del.error" role="alert"></p>
            <div class="st-foot"><button type="button" class="st-btn" style="padding:9px 14px;font-size:14px" @click="del.open = false">Cancel</button><button type="button" class="st-btn p" style="padding:9px 16px;font-size:14px" :disabled="busy" @click="confirmDelete()">Delete</button></div>
        </div>
    </div>

    {{-- Create field group: the library's field groups this contract does not have yet --}}
    <div class="st-ov" x-show="create.open" x-cloak @click.self="create.open = false">
        <div class="st-dlg" role="dialog" aria-modal="true" aria-label="Create field group">
            <h2>Create field group</h2>
            <p class="st-err" x-show="create.error" x-text="create.error" role="alert"></p>
            <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">
                <template x-for="item in library.filter(l => !l.used && !l.required)" :key="item.ref">
                    <button type="button" class="st-pill-btn" style="text-align:left;padding:10px 12px" :disabled="item.disabled || busy" @click="addGroup(item)"><b x-text="item.name"></b><br><span style="font-size:12px;color:#6b7280" x-text="item.hint || (item.count + (item.count === 1 ? ' field' : ' fields'))"></span></button>
                </template>
            </div>
            <div style="color:#6b7280" x-show="!library.filter(l => !l.used && !l.required).length">Every field group is already in this contract.</div>
            <div class="st-foot"><button type="button" class="st-btn" style="padding:9px 14px;font-size:14px" @click="create.open = false">Close</button></div>
        </div>
    </div>

    <div class="cb-toast" :class="{bad: toastBad}" x-show="toastText !== ''" x-cloak role="status" x-text="toastText"></div>
</div>

<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
@verbatim
window.structurePage = function (cfg) {
    const PILLS = Object.entries(cfg.typePills).map(([key, pill]) => ({key: key, name: pill[0], tip: pill[1]}));
    const OWN = cfg.typePills.choice[0]; const FROM = cfg.typePills.from[0];
    const TYPE_KEYS = Object.fromEntries(PILLS.map(p => [p.name, p.key === 'from' ? 'choice' : p.key]));
    const TYPE_NAMES = {text: 'Text', number: 'Number', money: 'Money', date: 'Date', yes_no: 'Yes or no', file: 'File', long_text: 'Long text', email: 'Email', phone: 'Phone', colour: 'Colour', relation: 'Relation', component: 'Component'};
    const SHOWS = {order: ['order_form'], invoice: ['invoice'], label: ['packing_slip'], record: []};
    const USED = {record: 'Stored only: nothing uses it yet', order: 'Asked on the order form', invoice: 'Printed on the invoice', label: 'Printed on the delivery label'};
    return {
        cards: [], library: [], canEdit: false, sel: null, busy: false, stale: false, staleText: cfg.stale, toastText: '', toastBad: false, _t: null,
        typePills: PILLS, OWN: OWN, FROM: FROM,
        doesList: [{key: 'record', label: 'Stored only'}, {key: 'order', label: 'Asked on the order form'}, {key: 'invoice', label: 'Printed on the invoice'}, {key: 'label', label: 'Printed on the delivery label'}],
        whoList: Object.entries(cfg.provides).map(([key, label]) => ({key: key, label: label, tip: cfg.providesTips[key]})),
        add: {open: false, id: null, ty: 'Text', name: '', kind: 'Pick one', list: 0, does: 'record', who: 'southern_uniforms', choices: '', error: '', keep: null},
        ren: {open: false, group: false, id: null, name: '', error: ''}, del: {open: false, id: null, label: '', error: ''}, create: {open: false, error: ''},

        init() {
            this.load(cfg.board);
            const want = new URLSearchParams(window.location.search).get('group');
            this.sel = (this.cards.find(c => c.id === want) || this.cards[0] || {}).id || null;
        },
        load(board) { this.cards = board.cards; this.library = board.library; this.canEdit = board.canEdit; if (!this.cards.find(c => c.id === this.sel)) { this.sel = (this.cards[0] || {}).id || null; } },
        get cur() { return this.cards.find(c => c.id === this.sel) || null; },
        get fillUrl() { return (this.cur && cfg.fillUrls[this.cur.component]) || ''; },
        get locked() { const k = this.cur && this.cur.control; return !!k && k.groupLocked && !k.lockedByMe; },
        get lists() {
            const out = [];
            this.cards.forEach(c => { if (!this.cur || c.id === this.cur.id) { return; } c.fields.forEach(f => { if (f.pickable) { out.push({card: c.id, field: f.id, label: (f.list && c.listWord) ? c.listWord : f.label}); } }); });
            return out;
        },
        card(id) { return this.cards.find(c => c.id === id); },
        pick(id) { this.sel = id; const u = new URL(window.location.href); u.searchParams.set('group', id); window.history.replaceState({}, '', u); },
        offWhy(action, f) {
            if (!this.canEdit) { return 'You can’t change this contract.'; }
            if (this.locked) { const by = this.cur.control.lockedBy; return 'This field group is locked' + (by ? ' by ' + by : '') + '. Only the person who locked it can change it.'; }
            if (action === 'renameGroup') { return this.cur.renamable ? '' : this.cur.renameWhy; }
            if (action === 'hide') { return f.hideWhy || ''; }
            if (action === 'require') { return f.requireWhy || (f.hidden ? 'Show the field first. A hidden field can’t be required.' : ''); }
            return '';
        },
        madeText() {
            const k = this.cur.control; const who = k.withContract ? 'Created with the contract' : 'Created' + (k.createdBy ? ' by ' + k.createdBy : '');
            return who + (k.createdOn ? ' on ' + k.createdOn : '') + (k.groupLocked ? (k.lockedBy ? ' · Locked by ' + k.lockedBy : ' · Locked') : '');
        },
        typeText(f) {
            if (f.list) { return 'List'; }
            if (f.type === 'choice') {
                const base = (f.settings && f.settings.multiple) ? 'Pick several' : 'Pick one';
                if (f.from) { const src = this.card(f.from.card); const sf = src && src.fields.find(x => x.id === f.from.field); return base + ' from ' + (sf ? sf.label : 'a list'); }
                return f.from ? base : OWN;
            }
            return TYPE_NAMES[f.type] || f.type;
        },
        usedText(f) {
            if (f.engine) { const l = (f.links || []).join('; '); return l ? l.charAt(0).toUpperCase() + l.slice(1) : 'Shown on Details'; }
            const s = f.showsOn || [];
            if (s.includes('order_form')) { return USED.order; }
            if (s.includes('invoice')) { return USED.invoice; }
            if (s.includes('packing_slip')) { return USED.label; }
            return USED.record;
        },
        usedLine() { return USED[this.add.does]; },
        touch() {
            // A field asked of the person ordering is filled in on the order form; anything else is not.
            if (this.add.does === 'order') { this.add.who = 'orderer'; } else if (this.add.who === 'orderer') { this.add.who = 'southern_uniforms'; }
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
        closeAll() { this.add.open = this.ren.open = this.del.open = this.create.open = false; },
        control(control, on) { this.$wire.mountAction('controlGroup', {group: this.cur.id, control: control, on: on}); },

        // ---- add and edit a field ----
        openAdd() { this.add = {open: true, id: null, ty: 'Text', name: '', kind: 'Pick one', list: 0, does: 'record', who: 'southern_uniforms', choices: '', error: ''}; this.$nextTick(() => this.$refs.addName && this.$refs.addName.focus()); },
        openEdit(f) {
            const s = f.showsOn || []; const does = s.includes('order_form') ? 'order' : (s.includes('invoice') ? 'invoice' : (s.includes('packing_slip') ? 'label' : 'record'));
            const ty = f.type === 'choice' ? (f.from ? FROM : OWN) : (TYPE_NAMES[f.type] || 'Text');
            const at = f.from ? this.lists.findIndex(l => l.card === f.from.card && l.field === f.from.field) : 0;
            this.add = {open: true, id: f.id, ty: ty, name: f.label, kind: (f.settings && f.settings.multiple) ? 'Pick several' : 'Pick one', list: at < 0 ? 0 : at, does: does, who: f.filledBy || 'southern_uniforms', choices: (f.choices || []).join('\n'), error: '', keep: f};
        },
        async save() {
            const a = this.add; const name = a.name.trim();
            if (name === '') { a.error = 'Give the field a name.'; return; }
            const key = a.keep ? a.keep.type : TYPE_KEYS[a.ty];
            const isFrom = a.ty === FROM; const pick = isFrom ? this.lists[a.list] : null;
            if (isFrom && !pick) { a.error = 'There is no list to pick from yet.'; return; }
            const settings = key === 'choice' ? {multiple: isFrom && a.kind === 'Pick several', display: 'dropdown'} : (key === 'file' ? {types: ['pdf', 'image'], max_mb: 5, multiple: false} : (a.keep ? {...(a.keep.settings || {})} : {}));
            const input = {type: key, label: name, required: a.keep ? a.keep.required : false, unique: false, private: false, filled_by: a.who, shows_on: SHOWS[a.does], settings: settings,
                mode: key === 'choice' ? (isFrom ? 'from' : 'type') : 'keep', choices: a.choices, source: pick ? {card: pick.card, field: pick.field} : null};
            const res = await this.call('saveField', [this.cur.id, a.id, input]);
            if (!res.ok) { a.error = res.message; return; }
            a.open = false; this.toast(res.message);
        },
        // ---- built-in fields: rename, hide, require ----
        openRename(f) { this.ren = {open: true, group: false, id: f.id, name: f.label, error: ''}; },
        openRenameGroup() { this.ren = {open: true, group: true, id: this.cur.id, name: this.cur.name, error: ''}; },
        async saveRename() {
            const r = this.ren; const res = r.group ? await this.call('renameCard', [r.id, r.name]) : await this.call('saveField', [this.cur.id, r.id, {label: r.name}]);
            if (!res.ok) { r.error = res.message; return; }
            r.open = false; this.toast(res.message);
        },
        async toggle(f, what) { const res = await this.call('saveField', [this.cur.id, f.id, what === 'hidden' ? {hidden: !f.hidden} : {required: !f.required}]); this.toast(res.message, !res.ok); },
        openDelete(f) { this.del = {open: true, id: f.id, label: f.label, error: ''}; },
        async confirmDelete() { const res = await this.call('removeField', [this.cur.id, this.del.id]); if (!res.ok) { this.del.error = res.message; return; } this.del.open = false; this.toast(res.message); },
        // ---- field groups ----
        openCreate() { if (this.canEdit) { this.create = {open: true, error: ''}; } },
        async addGroup(item) {
            if (item.disabled || item.used) { return; }
            const before = this.cards.map(c => c.id);
            const res = await this.call('addComponent', [item.ref]);
            if (!res.ok) { this.create.error = res.message; return; }
            this.create.open = false; this.toast(res.message);
            const added = this.cards.find(c => !before.includes(c.id)); if (added) { this.pick(added.id); }
        },
    };
};
@endverbatim
</script>
