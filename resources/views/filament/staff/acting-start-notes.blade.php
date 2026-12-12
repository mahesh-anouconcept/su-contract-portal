{{-- What changes while staff act for a person. Escaped output only. --}}
<div class="rounded-lg bg-gray-50 p-3 text-sm text-gray-700 dark:bg-white/5 dark:text-gray-300">
    <p class="mb-2 font-medium text-gray-950 dark:text-white">While you act as {{ $name }}</p>
    <ul class="space-y-1">
        @foreach (['The session ends by itself after 30 minutes.', 'You cannot change their password, authenticator or saved cards.', 'Card payments are turned off. Orders use their allowance or the contract’s invoice.'] as $note)
            <li class="flex gap-2"><x-filament::icon icon="heroicon-m-check" class="mt-0.5 h-4 w-4 shrink-0 text-gray-500" />{{ $note }}</li>
        @endforeach
    </ul>
</div>
