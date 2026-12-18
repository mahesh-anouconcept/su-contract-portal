{{-- Step 1 of every structural change: one small Filament modal with six digit boxes. It checks the code on the server at once and stays open on a
     wrong one. Ask for it with `await window.cbAskCode(code => $wire.verifyStructureCode(code))`; it answers true once the code is accepted,
     false when the person cancels. The accepted code is kept on the server and spent by the one change that follows. --}}
@once
    <style>
        .cs-boxes{display:flex;gap:8px;justify-content:center}
        .cs-box{width:3rem}
        .cs-box input{text-align:center;font-size:1.25rem;font-weight:600;padding-inline:0}
        .cs-err{margin:12px 0 0;text-align:center;font-size:.875rem;color:var(--danger-600,#dc2626)}
    </style>

    <div x-data="cbCodeStep()" @cs-ask.window="ask($event.detail)" @modal-closed.window="closed($event.detail.id)">
        <x-filament::modal id="cs-code" width="sm" :close-by-clicking-away="false" :close-button="true">
            <x-slot name="heading">Enter the 6-digit code from your authenticator app</x-slot>

            <form x-on:submit.prevent="submit()">
                <div class="cs-boxes" x-ref="boxes" x-on:paste.prevent="paste($event)">
                    <template x-for="i in [0, 1, 2, 3, 4, 5]" :key="i">
                        <x-filament::input.wrapper class="cs-box" alpine-valid="error === ''">
                            <x-filament::input type="text" inputmode="numeric" pattern="[0-9]*" maxlength="6" autocomplete="one-time-code" x-bind:aria-label="'Digit ' + (i + 1)" x-bind:value="digits[i]" x-bind:disabled="busy" x-on:input="typed(i, $event)" x-on:keydown.backspace="back(i, $event)" x-on:focus="$event.target.select()" />
                        </x-filament::input.wrapper>
                    </template>
                </div>
                <p class="cs-err" x-show="error !== ''" x-text="error" role="alert"></p>
            </form>

            <x-slot name="footer">
                <x-filament::button color="gray" x-on:click="$dispatch('close-modal', {id: 'cs-code'})">Cancel</x-filament::button>
                <x-filament::button x-on:click="submit()" x-bind:disabled="busy || digits.join('').length < 6">Confirm</x-filament::button>
            </x-slot>
        </x-filament::modal>
    </div>

    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    @verbatim
    window.cbAskCode = function (verify) {
        return new Promise(resolve => window.dispatchEvent(new CustomEvent('cs-ask', {detail: {verify: verify, resolve: resolve}})));
    };
    window.cbCodeStep = function () {
        return {
            busy: false, error: '', digits: ['', '', '', '', '', ''], job: null,
            boxes() { return Array.from(this.$refs.boxes ? this.$refs.boxes.querySelectorAll('input') : []); },
            clear() { this.digits = ['', '', '', '', '', '']; this.boxes().forEach(b => b.value = ''); },
            focus(i) { this.$nextTick(() => { const b = this.boxes()[i]; b && b.focus(); }); },
            ask(job) {
                this.job && this.job.resolve(false);
                this.job = job; this.error = ''; this.busy = false; this.clear();
                this.$dispatch('open-modal', {id: 'cs-code'});
                setTimeout(() => this.focus(0), 60);
            },
            // The window was closed (Cancel, the cross or Escape) without an accepted code.
            closed(id) { if (id === 'cs-code' && this.job) { const job = this.job; this.job = null; job.resolve(false); } },
            // Digits only: anything else is dropped. A pasted or auto-filled run of digits spreads over the boxes.
            fill(from, text) {
                const d = text.replace(/\D/g, '').split('');
                d.forEach((c, k) => { if (from + k < 6) { this.digits[from + k] = c; } });
                this.boxes().forEach((b, k) => b.value = this.digits[k]);
                this.focus(Math.min(from + d.length, 5));
                if (this.digits.join('').length === 6) { this.$nextTick(() => this.submit()); }
            },
            typed(i, e) { this.error = ''; this.digits[i] = ''; this.fill(i, e.target.value); e.target.value = this.digits[i]; },
            paste(e) { this.error = ''; this.fill(0, (e.clipboardData || window.clipboardData).getData('text')); },
            back(i, e) { if (this.digits[i] === '' && i > 0) { e.preventDefault(); this.digits[i - 1] = ''; this.boxes()[i - 1].value = ''; this.focus(i - 1); } },
            async submit() {
                const code = this.digits.join('');
                if (code.length < 6 || this.busy || !this.job) { return; }
                this.busy = true; let res;
                try { res = await this.job.verify(code); } catch (e) { res = {ok: false, message: 'That could not be checked. Reload and try again.'}; }
                this.busy = false;
                if (res.ok) { const job = this.job; this.job = null; this.$dispatch('close-modal-quietly', {id: 'cs-code'}); job.resolve(true); return; }
                this.error = res.message; this.clear(); this.focus(0);
            },
        };
    };
    @endverbatim
    </script>
@endonce
