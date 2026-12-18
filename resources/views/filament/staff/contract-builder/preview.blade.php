{{-- Preview: what a person in a role would see, read from this draft by ContractPreview. Only the two roles; no internal role names. --}}
@include('filament.staff.contract-builder._details-styles')
<div class="cbd-asrow" role="group" aria-label="Preview as">Preview as
    @foreach ($roles as $role)
        <a href="{{ $role['url'] }}" class="cbd-pill{{ $role['on'] ? ' on' : '' }}" @if ($role['on']) aria-current="true" @endif>{{ $role['label'] }}</a>
    @endforeach
</div>
<div class="cbd-card" style="max-width:820px" data-test="preview">
    <div class="cbd-h">{{ $title }}</div>
    @foreach ($lines as $line)
        <div class="cbd-line">{{ $line }}</div>
    @endforeach
</div>
