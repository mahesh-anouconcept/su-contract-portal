{{-- "+ Add a field" at the bottom of a Details step. It opens the one "Add a field" window (the same as Structure's); saving calls addStepField, the same engine path as Structure. --}}
@if ($can)
    <div wire:ignore x-data>
        <button type="button" class="cbd-addlink" @click="$dispatch('afw-open', {card: @js($card)})">+ Add a field</button>
        @include('filament.staff.contract-builder.add-field-window', ['afw' => $afw, 'mode' => 'details'])
    </div>
@endif
