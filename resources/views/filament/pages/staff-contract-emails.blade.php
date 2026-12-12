<x-filament-panels::page>
    <x-filament::section heading="Contract" description="Choose a contract to see and change its emails.">
        <select wire:model.live="contractSlug" class="w-full rounded-lg border border-gray-300 p-2 text-sm dark:bg-gray-900 dark:border-white/10">
            <option value="">Choose a contract</option>
            @foreach ($this->contractOptions() as $slug => $name)
                <option value="{{ $slug }}">{{ $name }}</option>
            @endforeach
        </select>
    </x-filament::section>

    @if ($this->hasContract())
        <x-filament::section heading="Emails" description="Required emails (money, access and approval) cannot be switched off.">
            <table class="w-full text-sm">
                @foreach ($this->rows() as $row)
                    <tr class="border-b border-gray-200 dark:border-white/10">
                        <td class="py-2">{{ $row['label'] }}</td>
                        <td class="py-2 text-gray-500">{{ $row['required'] ? 'Required' : 'Optional' }}</td>
                        <td class="py-2 text-right">
                            @if ($row['required'])
                                On
                            @else
                                <x-filament::button size="sm" color="{{ $row['enabled'] ? 'success' : 'gray' }}" wire:click="toggle('{{ $row['key'] }}')">
                                    {{ $row['enabled'] ? 'On: switch off' : 'Off: switch on' }}
                                </x-filament::button>
                            @endif
                        </td>
                        <td class="py-2 text-right">
                            <x-filament::button size="sm" color="gray" wire:click="sendTest('{{ $row['key'] }}')">Send a test to me</x-filament::button>
                        </td>
                    </tr>
                @endforeach
            </table>
        </x-filament::section>
    @endif
</x-filament-panels::page>
