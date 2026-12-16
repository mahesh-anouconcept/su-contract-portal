@if (\App\Filament\Staff\Pages\ContractHub::canAccess())
    <div class="su-preview" data-test="sidebar-preview">
        <a href="{{ \App\Filament\Staff\Navigation\SidebarExtras::previewTarget() }}" class="su-preview-card" target="_blank" rel="noopener">
            {{ \App\Support\StaffIcon::svg('eye') }}
            <span class="min-w-0 flex-1 text-left">
                <span class="su-preview-title">Preview a client portal</span>
                <span class="su-preview-sub">See it as their staff do</span>
            </span>
            {{ \App\Support\StaffIcon::svg('chevron-right', 16) }}
        </a>
    </div>
@endif
