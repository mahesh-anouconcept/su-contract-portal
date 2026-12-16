{{-- The Blueprint, "This contract" (the approved mock). Alpine draws it from `board`; every change goes to the page's Livewire methods, which save through the contract engine. Text is always set with x-text, never as HTML. --}}
<style>
    .bp{--navy:#242256;--ink:#1d1d2b;--mute:#6b6b80;--line:#e6e6ee;--lav:#efeefa;position:fixed;inset:0;z-index:20;background:#fff;font:13px/1.4 Inter,system-ui,-apple-system,sans-serif;color:var(--ink);overflow:hidden}
    .bp *{box-sizing:border-box}
    .bp button{font-family:inherit}
    .bp header{height:52px;display:flex;align-items:center;gap:12px;padding:0 18px;border-bottom:1px solid var(--line);background:#fff}
    .bp header h1{font-size:16px;margin:0;font-weight:700;color:var(--ink)}
    .bp .back{display:inline-grid;place-items:center;width:28px;height:28px;border-radius:8px;border:1px solid var(--line);color:var(--navy);text-decoration:none;font-weight:700}
    .bp .back:hover{background:var(--lav)}
    .bp .pill{font-size:11px;padding:2px 8px;border-radius:99px;background:#ececf2;color:var(--mute)}
    .bp .tabs{display:flex;gap:4px;margin-left:24px;background:#f0f0f6;border-radius:9px;padding:3px}
    .bp .tabs span{padding:5px 14px;border-radius:7px;color:var(--mute);font-weight:600}
    .bp .tabs span.on{background:#fff;color:var(--navy);box-shadow:0 1px 3px rgba(0,0,0,.08)}
    .bp .tabs span.off{opacity:.55;cursor:not-allowed}
    .bp .hb{border:1px solid var(--line);background:#fff;border-radius:8px;padding:6px 12px;font:inherit;font-weight:600;color:var(--navy);cursor:pointer}
    .bp .hb:disabled{opacity:.45;cursor:not-allowed}
    .bp .btn{background:var(--navy);color:#fff;border:0;border-radius:8px;padding:8px 16px;font:inherit;font-weight:600;cursor:pointer}
    .bp .btn:disabled{opacity:.5;cursor:not-allowed}
    .bp .state{color:var(--mute);display:inline-flex;align-items:center;gap:8px}
    .bp .state.bad{color:#b42318}
    .bp .app{display:grid;grid-template-columns:230px 1fr;height:calc(100vh - 52px)}
    .bp .pal{background:#fff;border-right:1px solid var(--line);padding:14px;overflow:auto}
    .bp .grp{font-size:10px;letter-spacing:.08em;color:var(--mute);margin:14px 2px 6px}
    .bp .pi{display:flex;gap:8px;align-items:center;padding:7px 9px;border:1px solid var(--line);border-radius:9px;margin-bottom:6px;cursor:grab;background:#fff;user-select:none;touch-action:none}
    .bp .pi:hover,.bp .pi:focus-visible{border-color:var(--navy);background:var(--lav);outline:0}
    .bp .pi.off{opacity:.5;cursor:not-allowed;background:#fafafd}
    .bp .pi.off:hover{border-color:var(--line);background:#fafafd}
    .bp .sw{width:22px;height:20px;border-radius:5px;display:inline-grid;place-items:center;color:#fff;font-size:10px;font-weight:700;flex:none}
    .bp .new{width:100%;padding:8px;border:1.5px dashed #b9b7e3;border-radius:9px;background:var(--lav);color:var(--navy);font:inherit;font-weight:600;cursor:pointer}
    .bp .new:disabled{opacity:.5;cursor:not-allowed}
    .bp #cv{position:relative;overflow:auto;background:#f7f7fb;background-image:radial-gradient(#d9d9e6 1px,transparent 1px);background-size:18px 18px}
    .bp svg.lines{position:absolute;left:0;top:0;width:100%;height:100%;pointer-events:none}
    .bp svg.lines path{fill:none;stroke:#8b88e0;stroke-width:2;stroke-dasharray:6 4;pointer-events:stroke;cursor:pointer}
    .bp svg.lines rect{fill:#fff;stroke:#d6d4f3;pointer-events:all;cursor:pointer}
    .bp svg.lines text{font-size:11px;fill:#242256;pointer-events:none}
    .bp .card{position:absolute;width:240px;background:#fff;border:1px solid var(--line);border-radius:12px;box-shadow:0 6px 18px rgba(36,34,86,.08)}
    .bp .card:focus-visible{outline:0;border-color:var(--navy);box-shadow:0 0 0 3px rgba(36,34,86,.25)}
    .bp .card.hot{border-color:var(--navy);box-shadow:0 0 0 3px rgba(36,34,86,.15)}
    .bp .ch{display:flex;align-items:center;gap:8px;padding:9px 11px;border-bottom:1px solid var(--line);cursor:move;font-weight:700;background:#fafafd;border-radius:12px 12px 0 0;touch-action:none}
        .bp .foot{padding:6px 11px;text-align:right;border-top:1px dashed var(--line)}
    .bp .drop + .foot{border-top:0;padding-top:0}
    .bp .share{font-size:11px;border:1px solid var(--line);background:#fff;border-radius:6px;padding:2px 6px;cursor:pointer;color:var(--navy);font-weight:600}
    .bp .ch .acts{margin-left:auto;display:flex;align-items:center;gap:6px}
    .bp .ch button{border:0;background:none;color:var(--mute);cursor:pointer;padding:2px 4px}
    .bp .ch button:disabled{cursor:help;opacity:.6}
    .bp .f{display:flex;align-items:center;gap:7px;padding:6px 11px;border-bottom:1px solid #f3f3f7;cursor:pointer}
    .bp .f:hover,.bp .f:focus-visible{background:#fafafd;outline:0}
    .bp .f small{margin-left:auto;color:var(--mute)}
    .bp .own{width:6px;height:6px;border-radius:50%;background:#16a34a;flex:none}
    .bp .drop{display:block;width:100%;border:0;border-top:1px dashed var(--line);background:none;padding:7px 11px;color:var(--mute);font-size:12px;text-align:center;cursor:pointer;border-radius:0 0 12px 12px}
    .bp .card.hot .drop{color:var(--navy);background:var(--lav)}
    .bp .drop:focus-visible{outline:0;color:var(--navy);background:var(--lav)}
    .bp .changed{font-size:10px;font-weight:700;color:#b45309;background:#fef3c7;border-radius:99px;padding:1px 7px}
    .bp .ghost{position:fixed;pointer-events:none;z-index:50;opacity:.9}
    .bp .empty{position:absolute;inset:0;display:grid;place-items:center;color:var(--mute);font-size:15px;pointer-events:none}
    .bp .modal{position:fixed;inset:0;background:rgba(20,20,40,.45);display:grid;place-items:center;z-index:70}
    .bp .mbox{background:#fff;border-radius:14px;width:520px;max-width:95vw;max-height:92vh;overflow:auto;box-shadow:0 30px 80px rgba(0,0,0,.3)}
    .bp .mh{display:flex;align-items:center;gap:10px;padding:16px 20px;border-bottom:1px solid var(--line);font-weight:700;font-size:15px}
    .bp .mh .hb{margin-left:auto}
    .bp .mb{padding:18px 20px}
    .bp .mf{display:flex;justify-content:flex-end;gap:8px;padding:14px 20px;border-top:1px solid var(--line)}
    .bp label.l{display:block;font-weight:600;margin:0 0 6px}
    .bp input[type=text],.bp select,.bp textarea{width:100%;padding:9px 11px;border:1px solid var(--line);border-radius:8px;font:inherit;margin-bottom:14px;background:#fff;color:var(--ink)}
    .bp input[readonly],.bp textarea[readonly]{background:#fafafd;color:var(--mute)}
    .bp .q{font-weight:700;margin:4px 0 8px}
    .bp .opt{display:flex;gap:8px;align-items:center;padding:9px 11px;border:1px solid var(--line);border-radius:9px;margin-bottom:8px;cursor:pointer}
    .bp .opt.on{border-color:var(--navy);background:var(--lav)}
    .bp .sub{padding:4px 0 2px 26px}
    .bp .sub select{margin-bottom:8px}
    .bp .ex{color:var(--mute);font-size:12px;margin:-2px 0 10px 26px}
    .bp .err{color:#b42318;font-size:12px;margin:0 0 10px}
    .bp .tgrid{display:grid;grid-template-columns:1fr 1fr;gap:8px}
    .bp .toast{position:fixed;bottom:16px;left:50%;transform:translateX(-50%) translateY(70px);background:var(--ink);color:#fff;padding:9px 14px;border-radius:9px;transition:transform .2s;z-index:80}
    .bp .toast.show{transform:translateX(-50%) translateY(0)}
    .bp .toast.bad{background:#b42318}
    .bp .tip{display:inline-grid;place-items:center;width:15px;height:15px;border-radius:50%;border:1px solid #b9b9c9;color:var(--mute);font-size:9px;font-weight:700;cursor:help}
    .bp [x-cloak]{display:none !important}
    @media (prefers-reduced-motion: reduce){.bp .toast{transition:none}}
</style>

<div class="bp" x-data="blueprintCanvas(@js($board), @js($focus), @js($stale), @js($basics))" x-cloak wire:ignore
     @keydown.escape.window="closeDialogs()" @blueprint-changed.window="reload()">
    <header>
        <a class="back" href="{{ $exitUrl }}" title="Back to the contract" aria-label="Back to the contract">←</a>
        <h1>{{ $contractName }}</h1>
        <span class="pill">Blueprint</span>
        <nav class="tabs" aria-label="Blueprint views">
            <span class="off" aria-disabled="true" title="Coming later">Components</span>
            <span class="on" aria-current="page">This contract</span>
        </nav>
 @if ($canBasics)
            <button type="button" class="hb" style="margin-left:auto" @click="$wire.mountAction('contractBasics')">Contract basics</button>
        @endif
        <button type="button" class="hb" @if (! $canBasics) style="margin-left:auto" @endif @click="$wire.mountAction('liveCheck')">Before it can go live</button>
        <button type="button" class="hb" @click="undo()" :disabled="!board.canEdit || !board.canUndo || busy">↶ Undo</button>
        <span class="state" :class="{bad: bad}" role="status" aria-live="polite">
            <template x-if="stale"><span><span x-text="staleText"></span> <button type="button" class="hb" @click="reload()">Reload</button></span></template>
            <template x-if="!stale && busy"><span>Saving…</span></template>
            <template x-if="!stale && !busy && bad"><span x-text="badText"></span></template>
            <template x-if="!stale && !busy && !bad"><span>● Saved</span></template>
        </span>
    </header>

    <div class="app">
        <aside class="pal" aria-label="Components and field types">
            <button type="button" class="new" @click="openNewCard()" :disabled="!board.canEdit">+ New component</button>
            <div class="grp">COMPONENTS <span class="tip" title="Drag one onto the contract, or press Enter on it.">i</span></div>
            <div>
                <template x-for="p in board.palette" :key="p.key">
                    <div class="pi" :class="{off: p.disabled || p.placed || !board.canEdit}" role="button" tabindex="0"
                         :aria-label="'Add ' + p.label + ' to this contract'" :title="p.hint || (p.placed ? 'Already on this contract' : '')"
                         @pointerdown="startDrag($event, {comp: p.key}, $el)" @keydown.enter.prevent="addComponent(p.key)">
                        <span class="sw" style="background:var(--navy)">▣</span><span x-text="p.label"></span>
                        <small style="margin-left:auto;color:var(--mute)" x-text="p.hint || p.count"></small>
                    </div>
                </template>
            </div>
            <div class="grp">FIELDS <span class="tip" title="Drag a field onto a component to add it for this contract only, or press Enter on it.">i</span></div>
            <div>
                <template x-for="t in board.types" :key="t.key">
                    <div class="pi" :class="{off: !board.canEdit}" role="button" tabindex="0" :aria-label="'Add a ' + ($data.t?.name ?? '') + ' field'"
                         @pointerdown="startDrag($event, {type: t.key}, $el)" @keydown.enter.prevent="addFieldTo(null, t.key)">
                        <span class="sw" :style="'background:' + ($data.t?.color ?? '')" x-text="$data.t?.icon"></span><span x-text="$data.t?.name"></span>
                    </div>
                </template>
            </div>
        </aside>

        <div id="cv" x-ref="cv">
            <svg class="lines" x-ref="sv" aria-hidden="true"></svg>
            <div class="empty" x-show="!board.cards.length">Drag a component here to start</div>
            <template x-for="c in board.cards" :key="c.id">
                <div class="card" :class="{hot: hot === c.id}" :data-id="c.id" :style="'left:' + c.x + 'px;top:' + c.y + 'px'" tabindex="0"
                     :aria-label="c.name + ' component'" @focus="current = c.id" @keydown="cardKey($event, c)" @keyup="cardKeyUp($event, c)">
                    <div class="ch" @pointerdown="startMove($event, c)">
                        <span class="sw" style="background:var(--navy)">▣</span><span x-text="c.name"></span>
                        <span class="changed" x-show="c.changed" title="Changed for this contract only">Changed</span>
                        <span class="acts">
                        <button type="button" x-show="!c.locked" :disabled="!board.canEdit" title="Remove from this contract" :aria-label="'Remove ' + c.name + ' from this contract'" @click="removeCard(c)">✕</button>
                        <button type="button" x-show="c.locked" disabled title="Every contract needs this." :aria-label="c.name + ' is needed by every contract'">🔒</button>
                        </span>
                    </div>
                    <template x-for="f in c.fields" :key="f.id">
                        <div class="f" :data-f="f.id" role="button" tabindex="0" title="Click to change" :aria-label="fieldLabel(c, f)"
                             @click="openField(c, f)" @keydown.enter.prevent="openField(c, f)">
                            <span class="sw" :style="'background:' + typeInfo(f.type).color" x-text="typeInfo(f.type).icon"></span>
                            <span x-text="f.label"></span>
                            <span class="own" x-show="f.own" title="Added for this contract only"></span>
                            <small x-text="typeInfo(f.type).name"></small>
                        </div>
                    </template>
                    <button type="button" class="drop" :disabled="!board.canEdit" @click="addFieldTo(c, null)" :aria-label="'Add a field to ' + c.name">Drop a field here</button>
                    <div class="foot" x-show="c.settings && board.canEdit"><button type="button" class="share" @click="$wire.mountAction('cardSettings', {component: c.component})" :aria-label="c.name + ' settings'">Settings</button></div>
                </div>
            </template>
        </div>
    </div>

    {{-- Which type of field? (the keyboard way in, and a click on "Drop a field here") --}}
    <div class="modal" x-show="typeDlg.open" x-cloak @click.self="closeDialogs()">
        <div class="mbox" role="dialog" aria-modal="true" aria-labelledby="bp-type-title">
            <div class="mh"><span id="bp-type-title" x-text="typeDlg.title"></span><button type="button" class="hb" @click="closeDialogs()" aria-label="Close">✕</button></div>
            <div class="mb"><div class="tgrid">
                <template x-for="t in board.types" :key="t.key">
                    <button type="button" class="pi" style="margin:0;cursor:pointer;text-align:left" @click="chooseType(t.key)">
                        <span class="sw" :style="'background:' + ($data.t?.color ?? '')" x-text="$data.t?.icon"></span><span x-text="$data.t?.name"></span>
                    </button>
                </template>
            </div></div>
        </div>
    </div>

    {{-- New component --}}
    <div class="modal" x-show="cardDlg.open" x-cloak @click.self="closeDialogs()">
        <form class="mbox" role="dialog" aria-modal="true" aria-labelledby="bp-card-title" @submit.prevent="saveNewCard()">
            <div class="mh"><span id="bp-card-title">New component</span><button type="button" class="hb" @click="closeDialogs()" aria-label="Close">✕</button></div>
            <div class="mb">
                <label class="l" for="bp-card-name">Name of the new component</label>
                <input type="text" id="bp-card-name" x-ref="cardName" x-model="cardDlg.name" maxlength="60" placeholder="e.g. Uniform sizes">
                <p class="err" x-show="cardDlg.error" x-text="cardDlg.error"></p>
            </div>
            <div class="mf"><button type="button" class="hb" @click="closeDialogs()">Cancel</button><button type="submit" class="btn" :disabled="busy">Create</button></div>
        </form>
    </div>

    {{-- A field: its name and the plain questions --}}
    <div class="modal" x-show="dlg.open" x-cloak @click.self="closeDialogs()">
        <form class="mbox" role="dialog" aria-modal="true" aria-labelledby="bp-field-title" @submit.prevent="saveField()">
            <div class="mh">
                <span class="sw" :style="'background:' + typeInfo(dlg.type).color" x-text="typeInfo(dlg.type).icon"></span>
                <span id="bp-field-title" x-text="dlg.isNew ? 'New ' + typeInfo(dlg.type).name.toLowerCase() + ' field' : dlg.title"></span>
                <button type="button" class="hb" @click="closeDialogs()" aria-label="Close">✕</button>
            </div>
            <div class="mb">
                <label class="l" for="bp-field-name">Name</label>
                <input type="text" id="bp-field-name" x-ref="fieldName" x-model="dlg.label" maxlength="60" placeholder="e.g. Cost centre" :readonly="dlg.engine">

                <template x-if="dlg.type === 'choice' && !dlg.engine">
                    <div>
                        <div class="q">Where do the choices come from? <span class="tip" title="Type the choices yourself, or take them from a list on another component.">i</span></div>
                        <div class="opt" :class="{on: dlg.mode === 'type'}" @click="dlg.mode = 'type'"><input type="radio" name="bp-mode" :checked="dlg.mode === 'type'" @change="dlg.mode = 'type'">I'll type them</div>
                        <div class="sub" x-show="dlg.mode === 'type'"><textarea rows="3" x-model="dlg.choices" placeholder="One choice per line" aria-label="Choices, one per line"></textarea></div>
                        <div class="opt" :class="{on: dlg.mode === 'from'}" @click="dlg.mode = 'from'"><input type="radio" name="bp-mode" :checked="dlg.mode === 'from'" @change="dlg.mode = 'from'">From another component</div>
                        <div class="sub" x-show="dlg.mode === 'from'">
                            <template x-if="dlg.sources.length"><select x-model.number="dlg.source" aria-label="Choices come from"><template x-for="(s, i) in dlg.sources" :key="i"><option :value="i" x-text="s.label"></option></template></select></template>
                            <div class="ex" x-show="!dlg.sources.length">Add another component to this contract first.</div>
                        </div>
                        <div class="ex">For example: a staff member's Site comes from Sites › Site name.</div>
                    </div>
                </template>

                <template x-if="dlg.type === 'choice' && dlg.engine">
                    <div>
                        <div class="q">The choices <span class="tip" :title="dlg.fixed ? 'These choices are set by the portal and cannot be changed.' : 'One choice per line. Other components can take their choices from here.'">i</span></div>
                        <textarea rows="4" x-model="dlg.choices" :readonly="dlg.fixed" placeholder="One choice per line" aria-label="Choices, one per line"></textarea>
                    </div>
                </template>

                <template x-if="['number', 'money', 'yes_no'].includes(dlg.type) && !dlg.engine || dlg.varyOnly">
                    <div>
                        <div class="q">Is this the same for everyone? <span class="tip" title="It can be different for each choice of a pick list, for example each employment type.">i</span></div>
                        <template x-if="dlg.mode === 'keep'"><div class="ex" style="margin-left:0">Different for each… (set in Allowance set-up)</div></template>
                        <template x-if="dlg.mode !== 'keep'">
                            <div>
                                <div class="opt" :class="{on: dlg.mode === 'same'}" @click="dlg.mode = 'same'"><input type="radio" name="bp-mode" :checked="dlg.mode === 'same'" @change="dlg.mode = 'same'">Same for everyone</div>
                                <div class="opt" :class="{on: dlg.mode === 'vary'}" @click="dlg.mode = 'vary'"><input type="radio" name="bp-mode" :checked="dlg.mode === 'vary'" @change="dlg.mode = 'vary'">Different for each…</div>
                                <div class="sub" x-show="dlg.mode === 'vary'">
                                    <template x-if="dlg.sources.length"><select x-model.number="dlg.source" aria-label="Different for each"><template x-for="(s, i) in dlg.sources" :key="i"><option :value="i" x-text="s.label"></option></template></select></template>
                                    <div class="ex" x-show="!dlg.sources.length">Add a component with a pick list first.</div>
                                </div>
                                <div class="ex">For example: Amount per year is different for each Employment type.</div>
                            </div>
                        </template>
                    </div>
                </template>
                <p class="err" x-show="dlg.error" x-text="dlg.error" role="alert"></p>
            </div>
            <div class="mf">
                <button type="button" class="hb" style="margin-right:auto;color:#dc2626" x-show="!dlg.isNew && !dlg.engine" :disabled="busy" @click="removeField()">Remove field</button>
                <button type="button" class="hb" @click="closeDialogs()">Cancel</button>
                <button type="submit" class="btn" :disabled="busy || !board.canEdit || (dlg.mode === 'from' || dlg.mode === 'vary') && !dlg.sources.length">Save</button>
            </div>
        </form>
    </div>

    <div class="toast" :class="{show: toastText !== '', bad: toastBad}" role="status" x-text="toastText"></div>
</div>

<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
@verbatim
window.blueprintCanvas = function (board, focus, staleText, basics) {
    return {
        board, focus, staleText,
        busy: false, bad: false, badText: '', stale: false,
        hot: null, current: null, toastText: '', toastBad: false, _toast: null, _lastFocus: null, _keyTimer: null,
        typeDlg: {open: false, title: '', card: null},
        cardDlg: {open: false, name: '', error: ''},
        dlg: {open: false, isNew: false, card: null, field: null, type: 'text', label: '', title: '', mode: 'keep', choices: '', source: 0, sources: [], engine: false, fixed: false, varyOnly: false, error: ''},

        init() {
            this.$nextTick(() => this.lines());
            window.addEventListener('resize', () => this.lines());
            if (basics) { this.$nextTick(() => this.$wire.mountAction('contractBasics')); }
            if (this.focus) {
                const card = this.board.cards.find(c => c.part === this.focus);
                if (card) { this.$nextTick(() => { this.current = card.id; const el = this.cardEl(card.id); el && el.focus(); this.hot = card.id; setTimeout(() => this.hot = null, 2500); }); }
            }
        },

        typeInfo(key) { return this.board.types.find(t => t.key === key) || this.board.types[0]; },
        cardEl(id) { return this.$refs.cv.querySelector('.card[data-id="' + CSS.escape(id) + '"]'); },
        findCard(id) { return this.board.cards.find(c => c.id === id); },
        findField(ref) { const c = ref && this.findCard(ref.card); return c && c.fields.find(f => f.id === ref.field); },

        fieldLabel(c, f) {
            const t = this.typeInfo(f.type).name;
            const from = this.findField(f.from), vary = this.findField(f.vary);
            const how = from ? ', choices from ' + this.findCard(f.from.card).name + ' › ' + from.label : (vary ? ', different for each ' + vary.label : (f.varySetIn ? ', different for each, set in Allowance set-up' : ''));
            return f.label + ', ' + t + how + '. Press Enter to change it.';
        },

        // ---- talking to the server ----
        async call(method, args) {
            this.busy = true;
            let res;
            try { res = await this.$wire[method](...args); } catch (e) { res = {ok: false, message: 'That could not be saved. Reload and try again.', board: this.board}; }
            this.busy = false;
            this.board = res.board;
            this.bad = !res.ok;
            this.badText = res.ok ? '' : res.message;
            this.stale = !res.ok && res.message.startsWith('Someone else changed');
            this.$nextTick(() => this.lines());
            return res;
        },
        async reload() { const res = await this.call('reload', []); if (res.ok) { this.stale = false; this.toast('Reloaded'); } },
        async undo() { const res = await this.call('undo', []); this.toast(res.message, !res.ok); },

        toast(text, bad = false) { if (!text) return; this.toastText = text; this.toastBad = bad; clearTimeout(this._toast); this._toast = setTimeout(() => this.toastText = '', 2800); },

        // ---- components and cards ----
        async addComponent(key, x = null, y = null) {
            if (!this.board.canEdit) return;
            const p = this.board.palette.find(i => i.key === key);
            if (p && (p.disabled || p.placed)) { this.toast(p.hint || 'Already on this contract', true); return; }
            const res = await this.call('addComponent', [key, x, y]);
            this.toast(res.message, !res.ok);
        },
        openNewCard() { this.rememberFocus(); this.cardDlg = {open: true, name: '', error: ''}; this.$nextTick(() => this.$refs.cardName && this.$refs.cardName.focus()); },
        async saveNewCard() {
            const res = await this.call('addCard', [this.cardDlg.name, null, null]);
            if (res.ok) { this.closeDialogs(); this.toast(res.message); } else { this.cardDlg.error = res.message; }
        },
        async removeCard(c) { const res = await this.call('removeCard', [c.id]); this.toast(res.message, !res.ok); },

        // ---- moving cards ----
        startMove(e, c) {
            if (!this.board.canEdit || e.target.closest('button')) return;
            e.preventDefault();
            const sx = e.clientX - c.x, sy = e.clientY - c.y;
            let moved = false;
            const move = ev => { moved = true; c.x = Math.max(0, Math.round(ev.clientX - sx)); c.y = Math.max(0, Math.round(ev.clientY - sy)); this.$nextTick(() => this.lines()); };
            const up = async () => {
                window.removeEventListener('pointermove', move); window.removeEventListener('pointerup', up);
                if (moved) { const res = await this.call('moveCard', [c.id, c.x, c.y]); if (!res.ok) this.toast(res.message, true); }
            };
            window.addEventListener('pointermove', move); window.addEventListener('pointerup', up);
        },
        cardKey(e, c) {
            if (e.target !== e.currentTarget || !this.board.canEdit) return;
            const step = {ArrowLeft: [-16, 0], ArrowRight: [16, 0], ArrowUp: [0, -16], ArrowDown: [0, 16]}[e.key];
            if (!step) return;
            e.preventDefault();
            c.x = Math.max(0, c.x + step[0]); c.y = Math.max(0, c.y + step[1]);
            this.$nextTick(() => this.lines());
        },
        cardKeyUp(e, c) {
            if (e.target !== e.currentTarget || !['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown'].includes(e.key)) return;
            clearTimeout(this._keyTimer);
            this._keyTimer = setTimeout(async () => { const res = await this.call('moveCard', [c.id, c.x, c.y]); if (!res.ok) this.toast(res.message, true); }, 250);
        },

        // ---- dragging from the palette ----
        startDrag(e, what, src) {
            if (!this.board.canEdit) return;
            e.preventDefault();
            const ghost = src.cloneNode(true);
            ghost.classList.add('ghost'); ghost.style.width = src.offsetWidth + 'px';
            this.$root.append(ghost);
            const sx = e.clientX, sy = e.clientY;
            let far = false;
            const place = ev => { ghost.style.left = ev.clientX - 15 + 'px'; ghost.style.top = ev.clientY - 12 + 'px'; };
            const move = ev => {
                if (Math.abs(ev.clientX - sx) + Math.abs(ev.clientY - sy) > 4) far = true;
                place(ev);
                this.hot = null;
                if (what.type) { const card = document.elementFromPoint(ev.clientX, ev.clientY)?.closest('.card'); if (card) this.hot = card.dataset.id; }
            };
            const up = ev => {
                window.removeEventListener('pointermove', move); window.removeEventListener('pointerup', up);
                ghost.remove(); this.hot = null;
                const target = document.elementFromPoint(ev.clientX, ev.clientY);
                const box = this.$refs.cv.getBoundingClientRect();
                if (what.comp) {
                    if (!far) { this.addComponent(what.comp); }
                    else if (target && target.closest('#cv')) { this.addComponent(what.comp, Math.max(0, Math.round(ev.clientX - box.left + this.$refs.cv.scrollLeft - 120)), Math.max(0, Math.round(ev.clientY - box.top + this.$refs.cv.scrollTop - 18))); }
                } else if (what.type) {
                    const card = target && target.closest('.card');
                    if (card) { this.addFieldTo(this.findCard(card.dataset.id), what.type); }
                    else { far ? this.toast('Drop the field onto a component') : this.addFieldTo(null, what.type); }
                }
            };
            place(e);
            window.addEventListener('pointermove', move); window.addEventListener('pointerup', up);
        },

        // ---- the field dialog ----
        rememberFocus() { this._lastFocus = document.activeElement; },
        closeDialogs() {
            const open = this.typeDlg.open || this.cardDlg.open || this.dlg.open;
            this.typeDlg.open = this.cardDlg.open = this.dlg.open = false;
            if (open && this._lastFocus && this._lastFocus.focus) this._lastFocus.focus();
        },
        // The keyboard way: a field type, then the card it goes on (the card last focused, or the one the dialog asks for).
        addFieldTo(card, type) {
            if (!this.board.canEdit) return;
            this.rememberFocus();
            card = card || this.findCard(this.current) || (this.board.cards.length === 1 ? this.board.cards[0] : null);
            if (!card) { this.toast('Click a component first, then add the field', true); return; }
            if (type) { this.newField(card, type); return; }
            this.typeDlg = {open: true, title: card.name + ': choose a field type', card: card.id};
        },
        chooseType(type) { const card = this.findCard(this.typeDlg.card); this.typeDlg.open = false; if (card) this.newField(card, type); },
        newField(card, type) {
            this.openDialog(card, {id: null, label: '', type, own: true, engine: false, fixed: false, varyOnly: false, choices: [], from: null, vary: null, varySetIn: false}, true);
        },
        openField(c, f) { this.rememberFocus(); this.openDialog(c, f, false); },
        sourcesFor(card, f) {
            const kind = f.type === 'choice' ? 'from' : 'vary';
            return this.board.cards.filter(x => x.id !== card.id).flatMap(x => x.fields
                .filter(g => (g.type === 'choice' || g.list) && (kind === 'from' || !f.varyOnly || g.dimension))
                .map(g => ({card: x.id, field: g.id, label: x.name + ' › ' + g.label})));
        },
        openDialog(card, f, isNew) {
            const sources = this.sourcesFor(card, f);
            const target = f.type === 'choice' ? f.from : f.vary;
            const at = target ? sources.findIndex(s => s.card === target.card && s.field === target.field) : 0;
            let mode;
            if (f.type === 'choice') mode = f.from ? 'from' : 'type';
            else mode = f.varySetIn ? 'keep' : (f.vary ? 'vary' : 'same');
            this.dlg = {open: true, isNew, card: card.id, field: f.id, type: f.type, label: f.label, title: f.label, mode, choices: (f.choices || []).join('\n'),
                source: Math.max(0, at), sources, engine: f.engine, fixed: f.fixed, varyOnly: f.varyOnly, error: ''};
            this.$nextTick(() => { const el = this.$refs.fieldName; if (el) { el.focus(); el.select(); } });
        },
        async saveField() {
            const d = this.dlg;
            if (!d.engine && d.label.trim() === '') { d.error = 'Give the field a name.'; this.$refs.fieldName.focus(); return; }
            const input = {type: d.type, label: d.label, mode: d.mode, choices: d.choices, source: (d.mode === 'from' || d.mode === 'vary') ? (d.sources[d.source] || null) : null};
            const res = await this.call('saveField', [d.card, d.field, input]);
            if (res.ok) { this.closeDialogs(); this.toast(res.message); } else { d.error = res.message; }
        },
        async removeField() {
            const d = this.dlg;
            const res = await this.call('removeField', [d.card, d.field]);
            if (res.ok) { this.closeDialogs(); this.toast(res.message); } else { d.error = res.message; }
        },

        // ---- the dashed lines, drawn from the answers ----
        lines() {
            const svg = this.$refs.sv; if (!svg) return;
            while (svg.firstChild) svg.removeChild(svg.firstChild);
            const host = this.$refs.cv, cv = host.getBoundingClientRect(), ns = 'http://www.w3.org/2000/svg';
            let right = host.clientWidth, bottom = host.clientHeight;
            host.querySelectorAll('.card').forEach(k => { right = Math.max(right, k.offsetLeft + k.offsetWidth + 40); bottom = Math.max(bottom, k.offsetTop + k.offsetHeight + 40); });
            svg.style.width = right + 'px'; svg.style.height = bottom + 'px';
            this.board.cards.forEach(c => c.fields.forEach(f => {
                [['from', 'choices from'], ['vary', 'different for each']].forEach(([key, word]) => {
                    const ref = f[key]; if (!ref) return;
                    const src = this.findField(ref), a = src && this.$refs.cv.querySelector('.f[data-f="' + CSS.escape(src.id) + '"]'), b = this.$refs.cv.querySelector('.f[data-f="' + CSS.escape(f.id) + '"]');
                    if (!a || !b) return;
                    const ra = a.getBoundingClientRect(), rb = b.getBoundingClientRect();
                    const toRight = ra.left < rb.left, sl = host.scrollLeft - cv.left, st = host.scrollTop - cv.top;
                    const A = {x: (toRight ? ra.right : ra.left) + sl, y: ra.top + ra.height / 2 + st}, B = {x: (toRight ? rb.left : rb.right) + sl, y: rb.top + rb.height / 2 + st};
                    const dx = Math.max(40, Math.abs(B.x - A.x) / 2) * (toRight ? 1 : -1);
                    const open = () => this.openField(c, f);
                    const p = document.createElementNS(ns, 'path');
                    p.setAttribute('d', `M${A.x},${A.y} C${A.x + dx},${A.y} ${B.x - dx},${B.y} ${B.x},${B.y}`); p.addEventListener('click', open); svg.append(p);
                    const label = `${word} ${src.label}`, w = label.length * 5.9 + 14, mx = (A.x + B.x) / 2, my = (A.y + B.y) / 2;
                    const r = document.createElementNS(ns, 'rect');
                    r.setAttribute('x', mx - w / 2); r.setAttribute('y', my - 10); r.setAttribute('width', w); r.setAttribute('height', 20); r.setAttribute('rx', 10); r.addEventListener('click', open); svg.append(r);
                    const t = document.createElementNS(ns, 'text');
                    t.setAttribute('x', mx - w / 2 + 7); t.setAttribute('y', my + 4); t.textContent = label; svg.append(t);
                });
            }));
        },
    };
};
@endverbatim
</script>
