{{-- A field row, as the editor modal and the component page show it. $c is the Alpine variable of the component, $f of the field. --}}
<div class="cb-row cb-fr" role="listitem" draggable="true" :class="{drag: dragField === i, over: overField === i}" :data-field="f.id"
     @dragstart="fieldStart($event, i)" @dragend="fieldEnd()" @dragover="fieldOver($event, i)" @dragleave="overField = null" @drop="fieldDrop($event, {{ $c }}, i)"
     @click="openField({{ $c }}, f)" :style="(mode === 'library' && f.engine) ? '' : 'cursor:pointer'">
    <button type="button" class="cb-h" :disabled="!canEdit" :aria-label="'Move ' + f.label" @pointerdown.stop="handleDown = true" @pointerup="handleDown = false" @click.stop
            @keydown.arrow-up.prevent="moveField({{ $c }}, i, i - 1)" @keydown.arrow-down.prevent="moveField({{ $c }}, i, i + 1)">
        <svg width="12" height="16" viewBox="0 0 12 16" fill="currentColor" aria-hidden="true"><circle cx="3" cy="3" r="1.4"/><circle cx="9" cy="3" r="1.4"/><circle cx="3" cy="8" r="1.4"/><circle cx="9" cy="8" r="1.4"/><circle cx="3" cy="13" r="1.4"/><circle cx="9" cy="13" r="1.4"/></svg>
    </button>
    <span class="cb-tb sm" :style="tiStyle(f.type)"><svg class="cb-i"><use :href="'#cb-t-' + f.type"/></svg></span>
    <span class="cb-nm" :style="f.hidden ? 'opacity:.55' : ''" :title="f.hidden ? 'Hidden: not asked, not checked and not shown anywhere on this contract.' : ''" x-text="f.label"></span>
    <span class="cb-ty" x-text="fieldNote({{ $c }}, f)"></span>
    <span class="cb-ty cb-trunc" style="font-size:12px;min-width:0;flex:1" x-show="(f.links || []).length" :title="(f.links || []).join('; ')" x-text="'Built in: ' + (f.links || []).join('; ')"></span>
    <span class="cb-r">
        <span x-show="f.engine" title="Built in: you can rename it, hide it, require it and add a help tip, but it can’t be removed or change type." style="display:grid;place-items:center"><svg class="cb-i"><use href="#cb-lock"/></svg></span>
        <button type="button" x-show="!f.engine" :disabled="!canEdit || busy" :aria-label="'Remove ' + f.label" title="Remove" @click.stop="removeField({{ $c }}, f)"><svg class="cb-i"><use href="#cb-trash"/></svg></button>
    </span>
</div>
