{{-- Shown on every client page while a staff member acts for this person. It has no close button: only "End session" or the 30-minute limit ends it. Escaped output only. --}}
<div x-data="{
        expires: {{ $expiresAt->getTimestampMs() }},
        warnMs: {{ $warnMinutes * 60000 }},
        left: {{ max(0, $expiresAt->getTimestampMs() - now()->getTimestampMs()) }},
        tick() { this.left = this.expires - Date.now(); if (this.left <= 0) { window.location.reload(); } },
        get warning() { return this.left <= this.warnMs; },
        get minutes() { return Math.max(1, Math.ceil(this.left / 60000)); },
    }"
    x-init="setInterval(() => tick(), 10000)"
    data-acting-banner role="status"
    style="background:#d98a0b;color:#0e1726;font-size:13px;line-height:18px;padding:10px 40px;display:flex;align-items:center;gap:12px;position:sticky;top:0;z-index:60;">
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
    <div style="flex:1;display:flex;gap:8px;align-items:center;flex-wrap:wrap;min-width:0;">
        <span style="font-weight:500;">You are acting as {{ $person }} for {{ $contract }} — {{ $staff }} (Southern Uniforms)</span>
        <span style="opacity:.8;">· started {{ $startedAt }} · ends {{ $endsAt }} · every action is recorded</span>
        <strong x-show="warning" x-cloak style="font-weight:600;">· ends in <span x-text="minutes"></span> <span x-text="minutes === 1 ? 'minute' : 'minutes'"></span></strong>
    </div>
    <form method="POST" action="{{ $stopUrl }}" style="margin:0;">
        @csrf
        <button type="submit" style="background:#0e1726;color:#fff;border-radius:8px;padding:6px 12px;font-size:13px;font-weight:500;display:inline-flex;align-items:center;gap:6px;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
            End session
        </button>
    </form>
</div>
