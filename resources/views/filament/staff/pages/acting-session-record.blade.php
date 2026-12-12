{{-- One acting session for staff, Figma 35:886: what happened, session details and who may act. Escaped output only. --}}
@php
    $icons = [
        'shield' => 'M12 3 4 6v6c0 4.4 3.1 8.3 8 9 4.9-.7 8-4.6 8-9V6l-8-3Z',
        'x' => 'M18 6 6 18M6 6l12 12',
        'lock' => 'M7 11V8a5 5 0 0 1 10 0v3M5 11h14v10H5V11Z',
        'bag' => 'M6 7h12l1 13H5L6 7Zm3 0a3 3 0 0 1 6 0',
        'send' => 'M22 2 11 13M22 2l-7 20-4-9-9-4 20-7Z',
    ];
@endphp
<x-filament-panels::page>
    <div class="grid items-start gap-5 text-sm text-[#101828] dark:text-white lg:grid-cols-[minmax(0,1fr)_380px]" data-test="acting-session">
        <section class="su-card flex flex-col" style="height:auto" aria-label="What happened">
            <div class="px-5 pb-3 pt-4">
                <h2 class="su-h3">What happened</h2>
                <p class="text-[#667085]">Each line is recorded as {{ $staffName }} on behalf of {{ $personName }}.</p>
            </div>
            @foreach ($lines as $line)
                <div class="flex items-start gap-4 border-t border-[#eaecf0] px-5 py-3.5 {{ $line['blocked'] ? 'bg-[#fef3f2]' : '' }}" data-test="acting-line">
                    <span class="w-16 shrink-0 pt-1 text-xs text-[#667085]">{{ $line['time'] }}</span>
                    <span class="flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-full" style="background:#fdebc8;color:{{ $line['blocked'] ? '#b42318' : '#b45309' }}">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icons[$line['icon']] }}"/></svg>
                    </span>
                    <div class="min-w-0">
                        <p><span class="font-semibold">{{ $staffName }}</span> on behalf of <span class="font-semibold">{{ $personName }}</span> · {{ $line['text'] }}</p>
                        @if ($line['note'] !== null)<p class="text-xs {{ $line['blocked'] ? 'text-[#b42318]' : 'text-[#667085]' }}">{{ $line['note'] }}</p>@endif
                    </div>
                </div>
            @endforeach
        </section>

        <div class="flex flex-col gap-5">
            <section class="su-card flex flex-col px-5 py-5" style="height:auto" aria-label="Session details">
                <h2 class="su-h3 mb-3">Session details</h2>
                <dl class="grid grid-cols-[150px_1fr] gap-x-3 gap-y-2.5">
                    <dt class="text-[#667085]">Staff member</dt><dd class="font-medium">{{ $staffName }}</dd>
                    <dt class="text-[#667085]">Acted as</dt><dd class="font-medium"><a href="{{ $personUrl }}" class="hover:underline">{{ $personName }}</a> · {{ $roleName }}</dd>
                    <dt class="text-[#667085]">Contract</dt><dd class="font-medium">{{ $session->contract->name }}</dd>
                    <dt class="text-[#667085]">When</dt><dd class="font-medium">{{ $span }}</dd>
                    <dt class="text-[#667085]">Reason</dt><dd class="font-medium">{{ $session->reason }}</dd>
                    <dt class="text-[#667085]">Code checked</dt><dd class="font-medium">{{ $session->started_at->copy()->timezone('Australia/Sydney')->format('g:i a') }}</dd>
                    <dt class="text-[#667085]">Ended</dt><dd class="font-medium">{{ $endReason }}</dd>
                    <dt class="text-[#667085]">{{ $personName }} told</dt><dd class="font-medium">Not emailed. The contract’s admin sees it in their activity.</dd>
                </dl>
            </section>
            <div class="flex gap-3 rounded-xl p-3" style="background:#eff4ff;color:#3538cd">
                <svg width="16" height="16" class="mt-0.5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $icons['shield'] }}"/></svg>
                <div>
                    <p class="font-medium">Who can act on behalf</p>
                    <p class="mt-1 text-xs leading-5">Only staff whose role allows “Sign in as a person” can start a session, and each start needs a fresh code. The client’s admin sees these sessions in their own activity.</p>
                </div>
            </div>
        </div>
    </div>
</x-filament-panels::page>
