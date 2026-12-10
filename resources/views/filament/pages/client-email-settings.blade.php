<x-filament-panels::page>
    <x-filament::section heading="Emails your organisation sends" description="Required emails cannot be switched off. To change an optional email, ask Southern Uniforms.">
        <table class="w-full text-sm">
            @foreach ($this->rows() as $row)
                <tr class="border-b border-gray-200 dark:border-white/10">
                    <td class="py-2">{{ $row['label'] }}</td>
                    <td class="py-2 text-gray-500">{{ $row['required'] ? 'Required' : 'Optional' }}</td>
                    <td class="py-2 text-right">{{ $row['enabled'] ? 'On' : 'Off' }}</td>
                </tr>
            @endforeach
        </table>
    </x-filament::section>
</x-filament-panels::page>
