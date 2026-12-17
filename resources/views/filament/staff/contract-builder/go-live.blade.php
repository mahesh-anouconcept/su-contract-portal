{{-- Go live: the date orders open, what is still needed (the same reasons as the Details steps), and the button. The server checks everything again. --}}
@include('filament.staff.contract-builder._details-styles')
<div class="cbd-card" style="max-width:640px" data-test="go-live">
    <div class="cbd-h">Go live</div>
    <label style="display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:500">Orders open on
        <input type="text" wire:model="liveOn" inputmode="numeric" placeholder="DD/MM/YYYY" class="cbd-date" @disabled(! $canSee)>
    </label>
    @if ($needs !== [])
        <div style="font-size:14px;font-weight:600;margin-top:6px">Still needed</div>
        @foreach ($needs as $need)
            @if ($need['url'])
                <a href="{{ $need['url'] }}" class="cbd-need" data-test="go-live-need">{{ $need['text'] }}</a>
            @else
                <div class="cbd-need" data-test="go-live-need">{{ $need['text'] }}</div>
            @endif
        @endforeach
    @endif
    <button type="button" class="cbd-go" style="align-self:flex-start" wire:click="publishNow" wire:loading.attr="disabled" wire:target="publishNow" @disabled(! $canPublish)>Go live</button>
</div>
