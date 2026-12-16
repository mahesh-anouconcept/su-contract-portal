{{-- One field in the block editor's field list. Everything shown is escaped. --}}
<div class="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[13px]">
    <span class="font-semibold">{{ filled($label ?? null) ? $label : 'Unnamed field' }}</span>
    @if (! empty($required))
        <span class="text-[#6b6b80]">Required</span>
    @endif
    @if (! empty($choices))
        <span class="text-[#6b6b80]">{{ count($choices) }} {{ count($choices) === 1 ? 'option' : 'options' }}</span>
    @endif
    @if (! empty($kind))
        <span class="text-[#6b6b80]">{{ ['one' => '1 → 1', 'many' => '1 → ∞', 'many_to_many' => '∞ ↔ ∞'][$kind] ?? '' }}</span>
    @endif
</div>
