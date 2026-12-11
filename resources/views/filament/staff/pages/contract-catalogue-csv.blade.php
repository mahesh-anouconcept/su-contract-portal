<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div x-data="{ fileError: '' }">
        <x-filament::input.wrapper>
            <x-filament::input
                :id="$getId()"
                type="file"
                accept=".csv,text/csv"
                x-on:change="
                    fileError = '';
                    $wire.$set(@js($getStatePath()), '', false);
                    const file = $event.target.files[0];
                    if (!file) return;
                    if (file.size > @js(\App\Lunar\Staff\ContractPriceCsv::MAX_BYTES)) {
                        fileError = 'Choose a CSV file up to 2 MB.';
                        return;
                    }
                    try {
                        const text = new TextDecoder('utf-8', { fatal: true }).decode(await file.arrayBuffer());
                        if ($el.files[0] === file) $wire.$set(@js($getStatePath()), text, false);
                    } catch {
                        fileError = 'Choose a CSV file saved as UTF-8.';
                    }
                "
            />
        </x-filament::input.wrapper>
        <p class="mt-1 text-sm text-danger-600 dark:text-danger-400" role="alert" x-show="fileError" x-text="fileError"></p>
    </div>
</x-dynamic-component>
