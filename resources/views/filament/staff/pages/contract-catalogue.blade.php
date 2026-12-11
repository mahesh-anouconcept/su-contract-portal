<x-filament-panels::page>
    {{ $this->form }}

    @if ($this->contract() !== null)
        @if ($pendingCount = count($this->previewRows()))
            <x-filament::section compact>
                <p class="text-sm" role="status">
                    {{ trans_choice(':count variant has pending changes.|:count variants have pending changes.', $pendingCount) }}
                    Review the grid, then select Save.
                </p>
            </x-filament::section>
        @endif

        {{ $this->table }}
    @endif
</x-filament-panels::page>
