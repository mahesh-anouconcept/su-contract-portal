{{-- The printable returns slip of one return. Escaped output only. --}}
<x-filament-panels::page>
    @include('filament.returns.slip', ['slip' => $slip])
</x-filament-panels::page>
