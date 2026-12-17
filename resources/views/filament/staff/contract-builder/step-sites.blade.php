{{-- People and places step: the contract's sites with add, rename, address and remove. Each button asks the engine again. --}}
<div data-test="step-sites" style="display:flex;flex-direction:column;gap:10px">
    <div style="overflow-x:auto">
        <table style="width:100%;border-collapse:collapse;font-size:14px">
            <thead>
                <tr style="text-align:left;color:#667085;font-size:12px">
                    <th style="padding:6px 8px">Site</th>
                    <th style="padding:6px 8px">Delivery address</th>
                    <th style="padding:6px 8px">People</th>
                    <th style="padding:6px 8px"></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr data-site="{{ $row['id'] }}" style="border-top:1px solid #eef0f3">
                        <td style="padding:8px;padding-left:{{ 8 + $row['depth'] * 20 }}px;font-weight:{{ $row['head'] ? 600 : 400 }}">{{ $row['name'] }}@if ($row['head']) <span style="color:#667085;font-weight:400">(head office)</span>@elseif ($row['subAgent']) <span style="color:#667085">(sub-agent)</span>@endif</td>
                        <td style="padding:8px;color:{{ $row['address'] === null ? '#98a2b3' : '#0e1726' }}">{{ $row['address'] ?? 'No delivery address' }}</td>
                        <td style="padding:8px">{{ $row['people'] }}</td>
                        <td style="padding:8px;text-align:right;white-space:nowrap">
                            @if ($canEdit)<x-filament::link tag="button" size="sm" wire:click="mountAction('renameAccount', { account: {{ $row['id'] }} })">Rename</x-filament::link>@endif
                            @if ($canAddress)<x-filament::link tag="button" size="sm" wire:click="mountAction('editSiteAddress', { account: {{ $row['id'] }} })" style="margin-left:10px">Address</x-filament::link>@endif
                            @if ($canEdit && ! $row['head'])<x-filament::link tag="button" size="sm" color="danger" wire:click="mountAction('deactivateAccount', { account: {{ $row['id'] }} })" style="margin-left:10px">Remove</x-filament::link>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" style="padding:8px;color:#98a2b3">No sites yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($canAdd)
        <div style="display:flex;align-items:center;gap:8px">
            <x-filament::button color="gray" icon="heroicon-m-plus" :disabled="$branchesFull" wire:click="mountAction('addBranch')">Add a site</x-filament::button>
            <x-filament::icon icon="heroicon-o-information-circle" class="size-5" style="color:#8e8ea9;vertical-align:middle" x-tooltip="{ content: 'Adds a place under the head office or another site. Give it a delivery address with Address.', theme: $store.theme }" />
            @if ($branchesFull)<span style="margin-left:8px;font-size:12px;color:#b42323" data-test="add-disabled">The contract is at its branch limit.</span>@endif
        </div>
    @endif
</div>
