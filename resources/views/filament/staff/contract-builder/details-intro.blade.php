{{-- Only what a person must know that no step says: a contract with nothing to fill in yet. Every other note is in the step's (i). --}}
@if ($empty)
    <div class="cbd-empty" data-test="details-empty">There are no values to fill in yet. Add field groups in <a href="{{ $structureUrl }}">Structure</a>.</div>
@endif
