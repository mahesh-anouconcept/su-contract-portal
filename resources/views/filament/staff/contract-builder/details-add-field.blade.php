{{-- "+ Add a field" at the bottom of a Details step, and its "Add a field to <step>" window. Saving calls addStepField, the same engine path as Structure. --}}
@if ($can)
    <div wire:ignore x-data="cbdAddField(@js(['card' => $card, 'sources' => $sources, 'uses' => $uses, 'names' => $names, 'showsOn' => $showsOn, 'later' => $later, 'provides' => $provides, 'providesTips' => $providesTips, 'typePills' => $typePills]))" @keydown.escape.window="open = false">
        <button type="button" class="cbd-addlink" @click="show()">+ Add a field</button>

        <template x-teleport="body">
            <div x-show="open" x-cloak class="cbd-overlay" @click.self="open = false">
                <div role="dialog" aria-modal="true" aria-label="Add a field" style="background:#fff;border-radius:14px;width:100%;max-width:640px;padding:22px;box-sizing:border-box;display:flex;flex-direction:column;gap:16px;font-family:inherit;color:#111827">
                    <div style="font-size:18px;font-weight:600">Add a field to {{ $step }}</div>
                    <div style="display:flex;gap:8px;flex-wrap:wrap">
                        <template x-for="t in types" :key="t[0]">
                            <span role="button" tabindex="0" :class="ty === t[0] ? 'cbd-pill on' : 'cbd-pill'" style="display:inline-flex;align-items:center;gap:6px;white-space:nowrap" @click="ty = t[0]"><span x-text="t[1]"></span><span class="cbd-tip" tabindex="0" role="img" aria-label="About this choice" style="color:inherit"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="cbd-bubble" x-text="t[2]"></span></span></span>
                        </template>
                    </div>
                    <label style="display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:500">Name
                        <input type="text" x-model="name" maxlength="60" x-ref="nameBox" style="padding:9px 11px;border:1px solid #d1d5db;border-radius:8px;font-size:14px;font-family:inherit">
                    </label>
                    <template x-if="ty === 'choice'">
                        <label style="display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:500">Choices, one on each line
                            <textarea x-model="choices" rows="3" style="padding:9px 11px;border:1px solid #d1d5db;border-radius:8px;font-size:14px;font-family:inherit"></textarea>
                        </label>
                    </template>
                    <template x-if="ty === 'from'">
                        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-size:14px">
                            <button type="button" @click="kind = 'one'" :class="kind === 'one' ? 'cbd-pill on' : 'cbd-pill'">Pick one</button>
                            <button type="button" @click="kind = 'several'" :class="kind === 'several' ? 'cbd-pill on' : 'cbd-pill'">Pick several</button>
                            <span>from</span>
                            <template x-for="(l, i) in sources" :key="l.card + l.field">
                                <button type="button" @click="source = i" :class="source === i ? 'cbd-pill on' : 'cbd-pill'" x-text="l.label"></button>
                            </template>
                            <span x-show="!sources.length" style="color:#4b5563">This contract has no pick lists yet.</span>
                        </div>
                    </template>
                    <div style="display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:500">What does this field do?
                        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                            <template x-for="(label, key) in names" :key="key">
                                <button type="button" @click="pickDoes(key)" :class="does === key ? 'cbd-pill on' : 'cbd-pill'" x-text="label"></button>
                            </template>
                            <template x-for="label in later" :key="label">
                                <span class="cbd-pill cbd-off" aria-disabled="true"><span x-text="label"></span>
                                    <span class="cbd-tip" tabindex="0" role="img" :aria-label="'About ' + label"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="cbd-bubble">Coming later</span></span>
                                </span>
                            </template>
                        </div>
                    </div>
                    <div style="display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:500" >Who provides it
                        <div style="display:flex;gap:6px;flex-wrap:wrap">
                            <template x-for="(label, key) in provideChoices()" :key="key">
                                <span role="button" tabindex="0" :class="by === key ? 'cbd-pill on' : 'cbd-pill'" :style="'display:inline-flex;align-items:center;gap:6px;white-space:nowrap;' + (off(key) ? 'opacity:.5;cursor:not-allowed' : '')" :aria-disabled="off(key)" @click="if (!off(key)) { by = key; }"><span x-text="label"></span><span class="cbd-tip" tabindex="0" role="img" aria-label="About this choice" style="color:inherit"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="9"></circle><path d="M12 11v5M12 8h.01"></path></svg><span class="cbd-bubble" x-text="off(key) ? 'Only for fields asked on the order form' : cfg.providesTips[key]"></span></span></span>
                            </template>
                        </div>
                    </div>
                    <div style="background:#f7f7f9;border-radius:8px;padding:10px 12px;font-size:13px;color:#374151">Where it is used: <span x-text="uses[does]"></span></div>
                    <div role="alert" x-show="error" x-text="error" style="padding:10px 12px;border-radius:8px;background:#fef2f2;color:#b91c1c;font-size:13px"></div>
                    <div style="display:flex;justify-content:flex-end;gap:8px">
                        <button type="button" @click="open = false" style="border:1px solid #d1d5db;background:#fff;border-radius:8px;padding:9px 14px;font-size:14px;cursor:pointer;font-family:inherit">Cancel</button>
                        <button type="button" @click="add()" :disabled="busy" style="background:#262056;color:#fff;border:0;border-radius:8px;padding:9px 16px;font-size:14px;font-weight:600;cursor:pointer;font-family:inherit">Add field</button>
                    </div>
                </div>
            </div>
        </template>
    </div>

    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    @verbatim
    window.cbdAddField = function (cfg) {
        return {
            open: false, busy: false, error: '', name: '', ty: 'text', kind: 'one', source: 0, choices: '', does: 'record', by: 'southern_uniforms',
            sources: cfg.sources, uses: cfg.uses, names: cfg.names, later: cfg.later,
            types: Object.entries(cfg.typePills).map(([key, pill]) => [key, pill[0], pill[1]]),
            show() { this.error = ''; this.name = ''; this.open = true; this.$nextTick(() => this.$refs.nameBox && this.$refs.nameBox.focus()); },
            pickDoes(key) { this.does = key; if (key === 'order_form') { this.by = 'orderer'; } else if (this.by === 'orderer') { this.by = 'southern_uniforms'; } },
            provideChoices() { return cfg.provides; },
            off(key) { return key === 'orderer' && this.does !== 'order_form'; },
            async add() {
                this.error = '';
                const from = this.ty === 'from';
                const pick = from ? this.sources[this.source] : null;
                if (from && !pick) { this.error = 'Pick which list this field takes its choices from.'; return; }
                const type = from ? 'choice' : this.ty;
                const input = {
                    type, label: this.name, required: false, filled_by: this.by, shows_on: cfg.showsOn[this.does],
                    mode: type === 'choice' ? (from ? 'from' : 'type') : 'keep', choices: this.choices, source: pick ? {card: pick.card, field: pick.field} : null,
                    settings: from ? {multiple: this.kind === 'several'} : (type === 'file' ? {types: ['pdf', 'image'], max_mb: 5} : {}),
                };
                this.busy = true;
                let res;
                try { res = await this.$wire.addStepField(cfg.card, input); } catch (e) { res = {ok: false, message: 'That could not be saved. Reload and try again.'}; }
                this.busy = false;
                if (res.ok) { window.location.reload(); } else { this.error = res.message; }
            },
        };
    };
    @endverbatim
    </script>
@endif
