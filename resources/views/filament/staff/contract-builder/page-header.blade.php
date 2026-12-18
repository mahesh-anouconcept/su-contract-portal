@php($actions = $this->getCachedHeaderActions())
<div>
    @if ($backUrl)
    <a class="su-back" href="{{ $backUrl }}" style="display:inline-flex;align-items:center;gap:6px;margin-bottom:14px;color:#666687;font-weight:600;text-decoration:none;font-size:14px">
        <x-filament::icon icon="heroicon-m-arrow-left" style="width:16px;height:16px" />Back to {{ $backLabel }}
    </a>
    @endif
    <x-filament-panels::header :actions="$actions" :heading="$this->getHeading()" :subheading="$this->getSubheading()" />
</div>
