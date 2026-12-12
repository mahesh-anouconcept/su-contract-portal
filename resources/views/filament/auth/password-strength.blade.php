{{--
    A hint under the new-password field (Figma 26:560): four bars and a word. It runs in the browser
    only and never decides anything: the server's rules (12 characters, not in a known breach) are
    unchanged. The meter is inside wire:ignore so a Livewire update leaves it alone.
--}}
<div class="su-strength" data-strength wire:ignore data-test="password-strength">
    <div class="su-strength-bars" aria-hidden="true"><i></i><i></i><i></i><i></i></div>
    <div class="su-strength-row">
        <span>Strength</span>
        <span class="su-strength-label" data-strength-label aria-live="polite"></span>
    </div>
</div>
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    (function () {
        if (window.suPasswordStrength) {
            return;
        }
        window.suPasswordStrength = true;
        var words = ['Too short', 'Weak', 'Okay', 'Good', 'Strong'];

        function score(value) {
            if (value.length === 0) {
                return -1;
            }
            if (value.length < 12) {
                return 0;
            }
            var classes = [/[a-z]/, /[A-Z]/, /[0-9]/, /[^A-Za-z0-9]/].filter(function (re) { return re.test(value); }).length;
            var points = 1 + (value.length >= 16 ? 1 : 0) + (classes >= 3 ? 1 : 0) + (value.length >= 20 ? 1 : 0);
            return Math.min(points, 4);
        }

        document.addEventListener('input', function (event) {
            var input = event.target;
            if (!(input instanceof HTMLInputElement) || input.getAttribute('autocomplete') !== 'new-password') {
                return;
            }
            var form = input.closest('form');
            var meter = form ? form.querySelector('[data-strength]') : null;
            if (!meter || form.querySelector('input[autocomplete="new-password"]') !== input) {
                return;
            }
            var level = score(input.value);
            meter.setAttribute('data-level', String(Math.max(level, 0)));
            meter.querySelector('[data-strength-label]').textContent = level < 0 ? '' : words[level];
        });
    })();
</script>
