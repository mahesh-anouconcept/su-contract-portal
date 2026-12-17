<x-contract-builder.shell :back="['url' => $backUrl, 'label' => 'Contracts']">
    @include('filament.staff.contract-builder._styles')
    <style>
        .na{max-width:980px}
        .na h1{margin:0 0 18px;font-size:26px;font-weight:700}
        .na-starts{display:flex;gap:10px;margin-bottom:18px;flex-wrap:wrap}
        .na-pill{background:#fff;color:#111827;border:1px solid #d1d5db;border-radius:8px;padding:7px 12px;font-size:13px;cursor:pointer;display:inline-flex;align-items:center;gap:6px}
        .na-pill.on{background:#262056;color:#fff;border-color:#262056;font-weight:500}
        .na-pill:disabled{opacity:.55;cursor:not-allowed;border-style:dashed}
        .na-pill .tip{color:inherit;opacity:.7}
        .na-cols{display:flex;gap:20px;flex-wrap:wrap;align-items:flex-start}
        .na-main{flex:999 1 460px;min-width:0;display:flex;flex-direction:column;gap:12px}
        .na-done{display:flex;flex-direction:column;gap:6px}
        .na-doneq{display:flex;justify-content:space-between;gap:10px;align-items:center;font-size:14px;color:#374151}
        .na-change{border:0;background:none;color:#262056;font-size:13px;font-weight:600;padding:4px;cursor:pointer}
        .na-you{align-self:flex-end;background:#262056;color:#fff;border-radius:12px 12px 2px 12px;padding:8px 13px;font-size:14px;max-width:80%}
        .na-ack{font-size:14px;color:#111827;background:#fff;border:1px solid #e5e7eb;border-radius:12px 12px 12px 2px;padding:9px 13px;max-width:85%}
        .na-ask{background:#fff;border:1px solid #c7c4e0;border-radius:12px;padding:18px;display:flex;flex-direction:column;gap:12px}
        .na-ask .q{font-size:17px;font-weight:600}
        .na-opts{display:flex;gap:8px;flex-wrap:wrap}
        .na-go{background:#262056;color:#fff;border:0;border-radius:8px;padding:10px 18px;font-size:14px;font-weight:600;cursor:pointer}
        .na-go:disabled{opacity:.5;cursor:not-allowed}
        .na-side{flex:1 1 260px;max-width:320px;background:#fff;border:1px solid #e5e7eb;border-radius:12px;padding:16px;display:flex;flex-direction:column;gap:8px}
        .na-side .l{font-size:13px;color:#374151;padding:6px 0;border-top:1px solid #f0f0f3}
        .na .na-in{padding:10px 12px;border:1px solid #d1d5db;border-radius:8px;margin:0;width:100%}
        .na .err{margin:0}
    </style>
    @php($tipIcon = '<svg class="cb-i"><use href="#cb-info"/></svg>')
    <div class="na">
        <h1>New contract</h1>
        <div class="na-starts" role="group" aria-label="How to start">
            <button type="button" class="na-pill {{ $start === 'guided' ? 'on' : '' }}" wire:click="chooseStart('guided')">Answer a few questions <span class="tip" title="I ask a few questions, one at a time, and build the draft from your answers. You can change anything afterwards.">{!! $tipIcon !!}</span></button>
            <button type="button" class="na-pill" disabled>Copy another contract <span class="tip" title="Coming later. It will copy another contract’s Structure and settings, but not its people, orders or invoices.">{!! $tipIcon !!}</span></button>
            <button type="button" class="na-pill {{ $start === 'blank' ? 'on' : '' }}" wire:click="chooseStart('blank')">Start blank (full control) <span class="tip" title="Starts with the built-in sections and their usual values. You set up everything yourself in Structure.">{!! $tipIcon !!}</span></button>
        </div>

        @if ($start === 'blank')
            <form class="na-ask" style="gap:14px" wire:submit="createBlank">
                <label class="q" for="na-blank">Contract name <span class="tip" title="How your team refers to it, for example Harbour Hotels 2027. It starts as a draft: nobody can order until it is set up and live.">{!! $tipIcon !!}</span></label>
                <input type="text" id="na-blank" class="na-in" wire:model="blankName" maxlength="120" placeholder="Contract name" autocomplete="off">
                @error('blankName')<p class="err" role="alert">{{ $message }}</p>@enderror
                <button type="submit" class="na-go" style="align-self:flex-end">Create contract</button>
            </form>
        @else
            <div class="na-cols">
                <div class="na-main">
                    @foreach ($done as $d)
                        <div class="na-done">
                            <div class="na-doneq"><span>{{ $d['text'] }}</span><button type="button" class="na-change" wire:click="change('{{ $d['key'] }}')">Change</button></div>
                            <div class="na-you">{{ $d['answer'] }}</div>
                            <div class="na-ack">{{ $d['ack'] }}</div>
                        </div>
                    @endforeach

                    @if ($ask)
                        <div class="na-ask">
                            <div class="q">{{ $ask['text'] }}</div>
                            @if ($ask['kind'] === 'name')
                                <form style="display:flex;gap:8px;align-items:center" wire:submit="answer('name')">
                                    <input type="text" class="na-in" style="flex:1" wire:model="client" aria-label="Client name" placeholder="Client name" maxlength="120" autocomplete="off">
                                    <button type="submit" class="na-go">Continue</button>
                                </form>
                                @error('answers.name')<p class="err" role="alert">{{ $message }}</p>@enderror
                            @elseif ($ask['kind'] === 'many')
                                <div class="na-opts">
                                    @foreach ($ask['choices'] as $value => $choice)
                                        <button type="button" class="na-pill {{ in_array($value, $ticks, true) ? 'on' : '' }}" role="checkbox" aria-checked="{{ in_array($value, $ticks, true) ? 'true' : 'false' }}" wire:click="toggleTick('{{ $value }}')">{{ in_array($value, $ticks, true) ? '✓ ' : '' }}{{ $choice['label'] }} <span class="tip" title="{{ $choice['tip'] }}">{!! $tipIcon !!}</span></button>
                                    @endforeach
                                </div>
                                @error('answers.unit')<p class="err" role="alert">{{ $message }}</p>@enderror
                                <button type="button" class="na-go" style="align-self:flex-start" wire:click="confirmTicks" @disabled($ticks === [])>Continue</button>
                            @else
                                <div class="na-opts">
                                    @foreach ($ask['choices'] as $value => $choice)
                                        @if ($ask['key'] === 'diff' && $value === 'other')
                                            <button type="button" class="na-pill {{ $pendingOther ? 'on' : '' }}" wire:click="askOwnName">{{ $choice['label'] }} <span class="tip" title="{{ $choice['tip'] }}">{!! $tipIcon !!}</span></button>
                                        @else
                                            <button type="button" class="na-pill" wire:click="answer('{{ $ask['key'] }}', '{{ $value }}')">{{ $choice['label'] }} <span class="tip" title="{{ $choice['tip'] }}">{!! $tipIcon !!}</span></button>
                                        @endif
                                    @endforeach
                                </div>
                                @if ($pendingOther)
                                    <form style="display:flex;flex-direction:column;gap:10px" wire:submit="answer('diff', 'other')">
                                        <input type="text" class="na-in" wire:model="ownName" aria-label="What is it called?" placeholder="What is it called? For example Shift" maxlength="60" autocomplete="off">
                                        @error('own')<p class="err" role="alert">{{ $message }}</p>@enderror
                                        <button type="submit" class="na-go" style="align-self:flex-start">Continue</button>
                                    </form>
                                @endif
                                @error('answers.'.$ask['key'])<p class="err" role="alert">{{ $message }}</p>@enderror
                            @endif
                            @error('answer')<p class="err" role="alert">{{ $message }}</p>@enderror
                        </div>
                    @endif

                    @if ($finished)
                        <div class="na-ask">
                            <div class="q">That’s all I need. You answered {{ $count }} questions.</div>
                            <div style="font-size:14px;color:#374151">Everything else starts with the usual values, and you can change any of it in Details.</div>
                            @if ($canBuild)
                                <button type="button" class="na-go" style="align-self:flex-start" wire:click="create" wire:loading.attr="disabled" wire:target="create">Create contract</button>
                            @else
                                <button type="button" class="na-go" style="align-self:flex-start" disabled title="Changing how a contract is set up needs the permission to change contract set-up.">Create contract</button>
                            @endif
                        </div>
                    @endif
                </div>
                <aside class="na-side" aria-label="Set up so far">
                    <div style="font-size:14px;font-weight:600">Set up so far</div>
                    @forelse ($summary as $line)
                        <div class="l">{{ $line }}</div>
                    @empty
                        <div class="l">Nothing yet. Each answer appears here.</div>
                    @endforelse
                </aside>
            </div>
        @endif
    </div>
</x-contract-builder.shell>
