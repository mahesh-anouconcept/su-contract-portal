{{-- The step list: the Details stages and, on a draft, Main admin and sites and Products and prices. Each step is its own address. --}}
@include('filament.staff.contract-builder._details-styles')
<nav aria-label="Contract steps" class="cbd-steps">
    @foreach ($steps as $index => $item)
        @php($on = $index === $current)
        <a @if ($item['url']) href="{{ $item['url'] }}" @endif @if ($on) aria-current="step" @endif class="cbd-step{{ $on ? ' on' : '' }}">
            <span class="cbd-st"><span>{{ $item['label'] }}</span>@if (! $item['done'] && ($item['reasons'] ?? []) !== [])<span class="cbd-why" data-test="step-reason">{{ implode('. ', $item['reasons']) }}</span>@endif</span>
            <span class="cbd-badge{{ $item['done'] ? ' done' : '' }}">{{ $item['done'] ? 'Done' : 'To do' }}</span>
        </a>
    @endforeach
</nav>
