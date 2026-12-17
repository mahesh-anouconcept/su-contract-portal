{{-- Main admin step: who the main admin is, and the two ways to set one. Every button asks the engine again. --}}
<div data-test="step-main-admin" style="display:flex;flex-direction:column;gap:10px">
    @if ($chosen)
        <div style="display:flex;align-items:center;gap:10px;border:1px solid #eef0f3;border-radius:10px;padding:10px 12px;background:#fbfbfc">
            <span style="flex:1;min-width:0">
                <span style="display:block;font-size:14px;font-weight:600;color:#0e1726">{{ $name ?? 'Main admin chosen' }}</span>
                @if ($email !== null)<span style="display:block;font-size:12px;color:#667085">{{ $email }} · {{ $account }}@if ($held) · Invitation held until you go live @endif</span>@endif
            </span>
            @if ($held && $canInvite)
                <x-filament::button color="gray" size="sm" wire:click="cancelHeldInvitation({{ $membership }})" wire:confirm="Cancel the held invitation? You can then choose or invite someone else as main admin.">Change</x-filament::button>
            @endif
        </div>
    @else
        <div style="display:flex;flex-wrap:wrap;gap:8px">
            @if ($canChoose)
                <x-filament::button color="gray" icon="heroicon-m-user" :disabled="$usersFull" wire:click="mountAction('chooseMainAdmin')">Choose a person already here</x-filament::button>
                <x-filament::icon icon="heroicon-o-information-circle" class="size-5" style="color:#8e8ea9;align-self:center" x-tooltip="{ content: 'Makes someone already in this contract its main admin and places them in the account you pick. Nothing is emailed.', theme: $store.theme }" />
            @endif
            @if ($canInvite)
                <x-filament::button color="gray" icon="heroicon-m-envelope" :disabled="$usersFull" wire:click="mountAction('inviteMainAdmin')">Invite by email</x-filament::button>
                <x-filament::icon icon="heroicon-o-information-circle" class="size-5" style="color:#8e8ea9;align-self:center" x-tooltip="{ content: 'Adds a new person as main admin. Before the contract is live the invitation is held and no email is sent.', theme: $store.theme }" />
            @endif
        </div>
        @if ($usersFull)<span data-test="invite-paused" style="font-size:12px;color:#b42323">The contract is at its user limit.</span>@endif
    @endif
</div>
