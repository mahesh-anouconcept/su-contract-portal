<div x-data="{ hidden: sessionStorage.getItem('address-banner-dismissed') === '1' }" x-show="! hidden" x-cloak
     class="mb-4 flex items-center justify-between gap-4 rounded-lg bg-warning-50 p-4 text-sm text-warning-800 ring-1 ring-warning-200">
    <span>Add your delivery address so your orders can be sent to you.
        <a href="{{ $url }}" class="font-semibold underline">Add your address</a>
    </span>
    <button type="button" class="text-warning-700 underline" x-on:click="sessionStorage.setItem('address-banner-dismissed', '1'); hidden = true">Dismiss</button>
</div>
