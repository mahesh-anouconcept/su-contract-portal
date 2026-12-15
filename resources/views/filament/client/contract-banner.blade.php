{{-- Task G2: why ordering is closed (warning), or that the contract is ending (info). Same shape as the address banner. Plain text, escaped. --}}
@php($isInfo = ($tone ?? 'warning') === 'info')
<div data-contract-banner data-tone="{{ $isInfo ? 'info' : 'warning' }}" role="status"
     @class(['mb-4 flex items-center justify-between gap-4 rounded-lg p-4 text-sm ring-1', 'bg-warning-50 text-warning-800 ring-warning-200' => ! $isInfo])
     @if ($isInfo) style="background-color: var(--info-50); color: var(--info-800); --tw-ring-color: var(--info-200);" @endif>
    <span>{{ $text }}</span>
</div>
