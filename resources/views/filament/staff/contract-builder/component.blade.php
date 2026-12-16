<x-contract-builder.shell :shell="$shell" :active="$entry['slug']" active-kind="component">
    @include('filament.staff.contract-builder._styles')
    <div x-data="cbBuilder(@js(['mode' => 'library', 'entry' => $entry, 'types' => $types, 'canEdit' => $canEdit, 'componentNames' => $componentNames, 'sources' => $sources, 'stale' => $stale]))" wire:ignore
         @keydown.escape.window="tg.open = st.open = false" x-cloak>
        <div class="cb-stale" x-show="stale" role="alert"><span x-text="staleText"></span> <button type="button" class="cb-btn" @click="reload()">Reload</button></div>

        <template x-for="c in cards" :key="c.id">
            <div>
                <div class="cb-top">
                    <input type="text" class="cb-name-edit" x-model="c.nameEdit" :size="Math.max(8, (c.nameEdit || '').length)" maxlength="60" aria-label="Component name"
                           :readonly="!c.renamable || !canEdit" @blur="finishName(c)" @keydown.enter.prevent="$el.blur()"
                           :title="c.renamable ? '' : 'A ready-made component keeps its name'">
                    <span class="cb-ty" x-text="'· ' + c.stage"></span>
                </div>
                <div class="cb-list" role="list">
                    <template x-for="(f, i) in c.fields" :key="f.id">
                        @include('filament.staff.contract-builder._rows', ['c' => 'c'])
                    </template>
                    <div class="cb-empty" x-show="!c.fields.length">No fields yet</div>
                    <button type="button" class="cb-add" :disabled="!canEdit" @click="openTypes(c)"><i><svg class="cb-i"><use href="#cb-plus"/></svg></i>Add another field to this component</button>
                </div>
            </div>
        </template>

        @include('filament.staff.contract-builder.editor')
    </div>
</x-contract-builder.shell>
