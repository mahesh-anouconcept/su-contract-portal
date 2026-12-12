{{-- Product groups, Figma 18:466: removable chips and an "Add to a group…" box. Escaped output only. --}}
@php
    $groups = $getLivewire()->screen()->groups();
    $canChange = \Illuminate\Support\Facades\Gate::allows('Update:Product');
@endphp
<div class="flex flex-col gap-3">
    <div class="flex flex-wrap gap-2" data-test="group-chips">
        @foreach ($groups['in'] as $group)
            <span class="flex h-[26px] items-center gap-1.5 rounded-md bg-[#eef0f3] pl-2 pr-1.5 text-xs font-medium leading-4 text-[#0e1726]" data-test="group-chip">
                {{ $group['name'] }}
                @if ($canChange)
                    <button type="button" wire:click="removeGroup({{ $group['id'] }})" class="flex size-3.5 items-center justify-center text-[#667085]" aria-label="Remove from {{ $group['name'] }}" data-test="group-remove">
                        <x-filament::icon icon="heroicon-m-x-mark" class="size-3" />
                    </button>
                @endif
            </span>
        @endforeach
    </div>
    @if ($canChange)
        <select wire:change="addGroup($event.target.value)" class="h-9 w-full rounded-lg border border-[#d0d5dd] bg-white px-3 text-sm leading-5 text-[#667085]" aria-label="Add to a group" data-test="group-add">
            <option value="">Add to a group…</option>
            @foreach ($groups['available'] as $id => $name)
                <option value="{{ $id }}">{{ $name }}</option>
            @endforeach
        </select>
    @endif
    <p class="text-xs font-medium leading-4 text-[#667085]">Groups sort the shop and drive allowance rules, e.g. “2 tops a year”.</p>
</div>
