@if ($show)
    <div class="cbd-scope" role="group" aria-label="Applies to">
        <button type="button" wire:click="setScope('all')" class="cbd-pill{{ $branchOn ? '' : ' on' }}">Same for all</button>
        @if ($branchable)
            <button type="button" wire:click="setScope('branch')" class="cbd-pill{{ $branchOn ? ' on' : '' }}">Per branch or site</button>
        @else
            <span class="cbd-pill cbd-off" aria-disabled="true">Per branch or site @include('filament.staff.contract-builder._tip', ['tip' => 'Coming later: this step’s own settings are the same for every branch and site. A field you add here can hold a value for each branch or site.', 'label' => 'About Per branch or site'])</span>
        @endif
    </div>
@endif
