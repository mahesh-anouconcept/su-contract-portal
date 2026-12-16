<x-contract-builder.shell :back="$backUrl ? ['url' => $backUrl, 'label' => 'Contracts'] : null">
    @include('filament.staff.contract-builder._styles')
    <style>
        .cb-sent{display:flex;align-items:center;gap:16px;padding:14px 22px;border-bottom:1px solid var(--line)}
        .cb-sent:last-child{border-bottom:0}
        .cb-sent .t{flex:1;min-width:0}
        .cb-sent em{font-style:normal;color:var(--p);font-weight:600}
        .cb-sent small{display:block;color:var(--mute);font-size:12px}
        .cb-sent .cb-btn{flex:none}
        .cb-soon{padding:48px 24px;text-align:center;color:var(--mute)}
        .cb-soon b{display:block;color:var(--ink);font-size:16px;margin:8px 0 4px}
        .cb-fil{display:flex;align-items:center;gap:10px;margin-bottom:14px}
        .cb-fil select{width:260px;margin:0}
        .cb-sec{font-size:16px;font-weight:700;margin:6px 0 10px}
        .cb-grp{font-size:13px;font-weight:600;color:var(--mute);margin:0 0 8px}
        .cb-3{display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px}
    </style>
    <div x-data="cbRelationships(@js(['contracts' => $contracts, 'hows' => $hows, 'canEdit' => $canEdit]))" @keydown.escape.window="dlg.open = false">
        <div class="cb-top" style="margin-bottom:10px">
            <h1>Relationships</h1>
            <div class="acts">
                <button type="button" class="cb-btn" disabled title="Coming later" aria-label="Diagram (coming later)">Diagram <x-filament::badge color="gray" size="sm">Coming later</x-filament::badge></button>
                <button type="button" class="cb-btn s" :disabled="!canEdit" @click="open(null)">+ New relationship</button>
            </div>
        </div>
        <p class="cb-sub" style="margin-top:0">How fields link, for example a Site takes its choices from Sites. Each link is part of one contract.</p>

        <div class="cb-fil">
            <label class="l" for="cb-rf" style="margin:0">Contract</label>
            <select id="cb-rf" x-model="filter">
                <option value="">All contracts</option>
                <template x-for="c in contracts" :key="c.slug"><option :value="c.slug" x-text="c.name"></option></template>
            </select>
        </div>

        <h2 class="cb-sec">Your relationships</h2>
        <template x-for="g in groups()" :key="g.slug">
            <section style="margin-bottom:18px">
                <h3 class="cb-grp" x-text="g.name"></h3>
                <div class="cb-list" style="border-radius:8px;overflow:hidden">
                    <template x-for="r in g.relationships" :key="r.card + r.field + r.how + r.that">
                        <div class="cb-sent">
                            <div class="t"><span class="cb-trunc" style="white-space:normal"><b x-text="r.this"></b> <em x-text="r.sentence"></em> <b x-text="r.that"></b></span></div>
                            <button type="button" class="cb-btn" x-show="r.how !== 'set_in'" :disabled="!canEdit" @click="open({...r, slug: g.slug})">Change</button>
                        </div>
                    </template>
                </div>
            </section>
        </template>
        <div class="cb-list" x-show="!groups().length" style="border-radius:8px;overflow:hidden">
            <div class="cb-soon">
                <x-filament::icon icon="heroicon-o-arrows-right-left" style="width:36px;height:36px;margin:0 auto;color:#a5a5ba" />
                <b>No relationships yet</b>
                Link two fields with New relationship.
            </div>
        </div>

        <h2 class="cb-sec" style="margin-top:28px">Built in (every contract)</h2>
        <p class="cb-sub" style="margin-top:0">Set by the system inside the ready-made field groups. They cannot be changed here.</p>
        <div class="cb-list" style="border-radius:8px;overflow:hidden">
            @foreach ($builtIn as $link)
                <div class="cb-sent">
                    <div class="t"><span class="cb-trunc" style="white-space:normal"><b>{{ $link['this'] }}</b> <em>{{ $link['sentence'] }}</em> <b>{{ $link['that'] }}</b></span></div>
                    <span style="display:inline-flex;align-items:center;gap:6px;color:var(--mute);white-space:nowrap" title="Set by the system. It cannot be changed here."><svg class="cb-i"><use href="#cb-lock"/></svg><span style="font-size:12px;font-weight:600">Built in</span></span>
                </div>
            @endforeach
        </div>

        <div class="cb-modal" x-show="dlg.open" x-cloak @click.self="dlg.open = false">
            <form class="cb-box" style="width:820px" role="dialog" aria-modal="true" aria-labelledby="cb-rel-title" @submit.prevent="save()">
                <div class="cb-bh"><span id="cb-rel-title" x-text="dlg.edit ? 'Change relationship' : 'New relationship'"></span><button type="button" class="cb-btn x" @click="dlg.open = false" aria-label="Close"><svg class="cb-i"><use href="#cb-close"/></svg></button></div>
                <div class="cb-bb">
                    <label class="l" for="cb-rc">Contract</label>
                    <select id="cb-rc" x-model="dlg.contract" :disabled="dlg.edit" @change="dlg.card = dlg.how = dlg.that = ''">
                        <option value="" disabled>Choose a contract</option>
                        <template x-for="c in contracts" :key="c.slug"><option :value="c.slug" x-text="c.name" :selected="c.slug === dlg.contract"></option></template>
                    </select>
                    <div class="cb-3">
                        <div>
                            <label class="l" for="cb-rt">This field</label>
                            <select id="cb-rt" x-model="dlg.card" :disabled="dlg.edit || !dlg.contract" @change="dlg.how = hows()[0] || ''; dlg.that = ''">
                                <option value="" disabled>Choose a field</option>
                                <template x-for="s in sources()" :key="s.card + s.field"><option :value="s.card + '|' + s.field" x-text="s.label" :selected="s.card + '|' + s.field === dlg.card"></option></template>
                            </select>
                        </div>
                        <div>
                            <label class="l" for="cb-rh">How</label>
                            <select id="cb-rh" x-model="dlg.how" :disabled="!dlg.card">
                                <option value="" disabled>Choose how</option>
                                <template x-for="h in hows()" :key="h"><option :value="h" x-text="hw[h]" :selected="h === dlg.how"></option></template>
                            </select>
                        </div>
                        <div>
                            <label class="l" for="cb-rw">That field</label>
                            <select id="cb-rw" x-model="dlg.that" :disabled="!dlg.card">
                                <option value="" disabled>Choose a field</option>
                                <template x-for="s in targets()" :key="s.card + s.field"><option :value="s.card + '|' + s.field" x-text="s.label" :selected="s.card + '|' + s.field === dlg.that"></option></template>
                            </select>
                        </div>
                    </div>
                    <p style="background:var(--pl);padding:10px 14px;border-radius:6px;margin:0" aria-live="polite">
                        <b x-text="label(dlg.card) || 'This field'"></b> <b style="color:var(--p)" x-text="hw[dlg.how] || 'is linked to'"></b> <b x-text="label(dlg.that) || 'That field'"></b>
                    </p>
                    <p class="err" style="margin-top:12px" x-show="dlg.error" x-text="dlg.error" role="alert"></p>
                </div>
                <div class="cb-bf"><button type="button" class="cb-btn" @click="dlg.open = false">Cancel</button>
                    <button type="submit" class="cb-btn s" :disabled="dlg.busy || !dlg.card || !dlg.how || !dlg.that"><span x-text="dlg.busy ? 'Saving…' : 'Finish'"></span></button></div>
            </form>
        </div>
    </div>

    <script>
        document.addEventListener('alpine:init', () => {
            Alpine.data('cbRelationships', (cfg) => ({
                contracts: cfg.contracts, hw: {...cfg.hows, set_in: 'is set in Allowance set-up'}, canEdit: cfg.canEdit, filter: '',
                dlg: {open: false, edit: false, contract: '', card: '', how: '', that: '', error: '', busy: false},
                groups() { return this.contracts.filter(c => (!this.filter || c.slug === this.filter) && c.relationships.length); },
                cur() { return this.contracts.find(c => c.slug === this.dlg.contract); },
                sources() { return this.cur() ? this.cur().sources : []; },
                hows() { const s = this.sources().find(x => x.card + '|' + x.field === this.dlg.card); return s ? s.hows : []; },
                targets() { const own = (this.dlg.card || '').split('|')[0]; return this.cur() ? this.cur().targets.filter(t => t.card !== own) : []; },
                label(key) { const all = this.cur() ? [...this.cur().sources, ...this.cur().targets] : []; const f = all.find(x => x.card + '|' + x.field === key); return f ? f.label : ''; },
                open(r) {
                    this.dlg = r
                        ? {open: true, edit: true, contract: r.slug, card: r.card + '|' + r.field, how: r.how, that: r.targetCard + '|' + r.targetField, error: '', busy: false}
                        : {open: true, edit: false, contract: this.filter || (this.contracts[0] ? this.contracts[0].slug : ''), card: '', how: '', that: '', error: '', busy: false};
                },
                async save() {
                    this.dlg.busy = true; this.dlg.error = '';
                    const [card, field] = this.dlg.card.split('|'); const [tc, tf] = this.dlg.that.split('|');
                    const res = await this.$wire.saveRelationship(this.dlg.contract, card, field, this.dlg.how, tc, tf);
                    this.dlg.busy = false;
                    if (res.ok) { window.location.reload(); } else { this.dlg.error = res.message; }
                },
            }));
        });
    </script>
</x-contract-builder.shell>
