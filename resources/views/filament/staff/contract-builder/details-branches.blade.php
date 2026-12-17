<div class="cbd-branches" role="group" aria-label="Branch or site">
    @foreach ($branches as $item)
        <button type="button" wire:click="setBranch({{ $item['id'] }})" class="cbd-pill{{ $item['on'] ? ' on' : '' }}">{{ $item['name'] }}</button>
    @endforeach
</div>
