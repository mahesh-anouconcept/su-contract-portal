# Task S2: Stripe test and live keys, stronger encryption, OWASP hardening (plan)

**Owner:** Claude. **Reviewer:** Codex (Fable stands in). **Date:** 11/12/2026. **Base:** main.
**Requested by the owner** on 11/12/2026:
- separate test and live Stripe modes, with keys entered in the panel
- the latest secure encryption across the app
- everything OWASP requires, checked

## Facts (from the code, 11/12/2026)

- `App\Settings\Integrations` stores one set of Stripe keys plus `stripe.mode`. Values saved in the panel override `.env`.
- Outside production, the mode is always `test`. The `.env` test keys are already used as the fallback.
- Secret settings are stored with Laravel's `encrypted` cast. The cipher is `AES-256-CBC` with HMAC-SHA256 (`config/app.php:98`).
- Laravel 13 supports `aes-256-gcm` (`Encrypter::$supportedCiphers`).
- Passwords use bcrypt (`config/hashing.php`). Local PHP 8.3 supports Argon2id. **cPanel is not yet confirmed.**

## Part 1: separate Stripe test and live keys

- **New keys in `Integrations::KEYS`:**
  - `stripe.test.publishable_key`, `stripe.test.secret_key`, `stripe.test.webhook_secret`
  - `stripe.live.publishable_key`, `stripe.live.secret_key`, `stripe.live.webhook_secret`
- **How the mode picks the keys:**
  - `stripeMode()` chooses the set.
  - Outside production, `test` is always used.
  - The `.env` fallback maps to the test set (`STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`).
  - Existing single-set rows are migrated into the set that matches their key prefix (`pk_test`/`sk_test` or `pk_live`/`sk_live`).
- **Checks on saved keys:**
  - A test key saved in a live slot is refused, and the other way round. The key prefixes are checked.
  - The webhook verifies the signature against the active mode's secret only.
- **Switching to live:**
  - Needs the super admin, a fresh one-time code (step-up) and production.
  - It is audited without values.
  - Staff get an alert when the mode changes.
- **Panel:** shows both sets, the source of each value (saved, server or none) and the last 4 characters only.

## Part 2: stronger encryption

- **Cipher.** Change it to `AES-256-GCM` (authenticated encryption).
  - Add a command, `security:reencrypt`. It reads every encrypted column with the old CBC encrypter and the current key, re-encrypts with GCM, and audits counts only.
  - The command is idempotent: it skips values already in GCM form.
  - Encrypted columns: integration secrets, MFA secrets and recovery codes, and any other `encrypted` cast found.
  - Sessions and cookies: one sign-out of every user at the switch. Document it in the release steps.
- **Key rotation.** Document `APP_PREVIOUS_KEYS`. The re-encrypt command also moves values from previous keys to the current key.
- **Passwords.** Change the hashing driver to `argon2id`.
  - `HASH_VERIFY=false` is needed only while bcrypt hashes remain. Laravel rehashes on sign-in (`rehash_on_login`).
  - Add a CI check that `PASSWORD_ARGON2ID` exists.
  - **The owner must confirm cPanel supports Argon2id.** Otherwise keep bcrypt with cost 12.
- **Post-quantum:**
  - AES-256 at rest is considered quantum-resistant: Grover's algorithm leaves about 128-bit security.
  - Post-quantum algorithms (ML-KEM, ML-DSA) replace key exchange and signatures, which here belong to TLS on the server.
  - Hybrid post-quantum TLS (X25519MLKEM768) depends on the host's web server and OpenSSL. This is a hosting question for the owner.
  - Nothing in the app needs a post-quantum library. No new package is added.

## Part 3: OWASP (ASVS 4.0.3 Level 2 and Top 10 2021)

- An Opus subagent runs a read-only audit (11/12/2026). Its findings are listed here and fixed in this task, or in named follow-ups if large.
- Expected areas:
  - security headers (CSP, frame-ancestors, HSTS, Referrer-Policy, Permissions-Policy)
  - session cookie flags
  - rate limits
  - the breached-password check
  - security event logging
  - upload validation

## Risks and tests

- **Decryption after the cipher switch.** Every encrypted value still decrypts after `security:reencrypt`. Running it twice changes nothing. A CBC value is read before the command runs, through a fallback decrypt.
- **Stripe key slots.**
  - A wrong-mode key is refused.
  - Live mode is refused outside production.
  - Live mode needs step-up.
  - The webhook uses the active secret only.
  - Both directions of the super admin permission are tested.
- **Passwords.** A bcrypt user signs in and is rehashed to Argon2id.
- **Headers.** One test per header.
- **Audit findings.** Each one gets a test.

## Checklist

- [ ] Plan review (Fable), including the OWASP audit findings
- [x] Build (S2a, 11/12/2026; S2b and S2c remain)
- [ ] Interim review (Opus)
- [ ] Final review (Fable), CI green, merge

## OWASP audit findings (Opus, 11/12/2026, main 280717d)

The audit found no High findings. S2 fixes everything below.

| # | ASVS / Top 10 | Severity | Fix in S2 |
|---|---|---|---|
| 1 | 14.4, 9.1.1 / A05 | Medium | Add a `SecurityHeaders` middleware on every response: `X-Frame-Options: DENY` and CSP `frame-ancestors 'none'`, `nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`, and a Permissions-Policy. HSTS (1 year) applies in production only. Start CSP in Report-Only mode with a report endpoint (rate-limited and logged), because Alpine and Livewire need inline code. Add an HTTPS redirect to `public/.htaccess`. |
| 2 | 5.1.5 / A04, A07 | Medium | Stop Host-header poisoning of reset links. Use `$middleware->trustHosts()` set to the `APP_URL` host, plus `URL::forceRootUrl(config('app.url'))` outside local. Test that a forged Host never produces a link on another domain. |
| 3 | 7.2.1, 7.2.2 / A09 | Medium | Log security events. Write audit rows for failed sign-ins, lockouts, wrong one-time codes and logouts, using a hashed email, the IP and the guard. Report 403s and `AuthorizationException`. |
| 4 | 7.1 / A09 | Medium | Email alerts to super admins. A `PaymentAlerts` mail implementation, plus a log channel that emails critical entries, for payment alerts, code-guessing and a missing webhook secret. Throttle repeated alerts. |
| 5 | 3.3.1, 3.3.2 | Medium | Sessions: 30 minutes idle (`SESSION_LIFETIME=30`) and a 12-hour absolute limit, enforced in `StaffPanelAccess` and `ClientPanelAccess`. |
| 6 | 3.4.1 / A05 | Low | `config/session.php` defaults `secure` and `encrypt` to true. |
| 7 | 14.2.1 / A06 | Low | Commit `package-lock.json` and add `npm ci && npm audit --audit-level=high` to CI. |
| 8 | 2.4.1 / A02 | Low | Use Argon2id, which removes bcrypt's 72-byte limit (Part 2). Until then, refuse passwords over 72 bytes. |
| 9 | 11.1.4 / A04 | Low | Rate-limit the Stripe webhook at `throttle:120,1`. |
| 10 | 4.1.5 / A01 | Low | Turn on `strictAuthorization()` for the client panel. |
| 11 | 6.1.1 / A02 | Low | A production health check fails when `BACKUP_ARCHIVE_PASSWORD` is empty. |

The lead OKs the shared files these fixes need: `bootstrap/app.php`, `config/session.php`, `config/app.php`, `config/hashing.php`, `routes/web.php`, `.github/workflows/checks.yml`, `public/.htaccess`, `package-lock.json`, `ClientPanelProvider`, `StaffPanelAccess` and `ClientPanelAccess`.

## Changes from the Fable plan review (11/12/2026)

S2 is split into three PRs. They are built in this order: **S2a OWASP fixes, then S2b Stripe test and live, then S2c AES-256-GCM and Argon2id.** This PR (#51) builds S2a.

### S2a: OWASP fixes (this PR)

**Headers**
- These are enforced at once:
  - `frame-ancestors 'none'` and `X-Frame-Options: DENY`
  - `nosniff`
  - Referrer-Policy and Permissions-Policy
  - HSTS, in production only
  - `Cache-Control: no-store` on signed-in pages
- The content policy (CSP) starts as Report-Only, with an enforcement date before launch recorded in TASKS.md. The policy:
  - `default-src 'self'`
  - `script-src 'self' 'nonce-…' 'unsafe-eval' https://js.stripe.com`, with the nonce from `Vite::useCspNonce`
  - `style-src 'self' 'unsafe-inline'`
  - Stripe allowed in `frame-src` and `connect-src`
  - `object-src 'none'`
  - `base-uri 'self'` and `form-action 'self'`
- No package is used.
- The CSP report endpoint is rate-limited, size-limited and logged.

**Host and redirects**
- `trustHosts` is set to the `APP_URL` host. Laravel skips it in local and testing, so the test allows for that.
- Before using `forceRootUrl`, confirm there is one canonical host. Check `BrandedSignInController`. Do not trust proxies.
- `.htaccess` redirects to HTTPS.

**Security events**
- Audit rows record:
  - failed sign-ins
  - lockouts
  - wrong one-time codes
  - logouts
- 403 responses are reported.
- The person is notified when their password, email or MFA settings change (ASVS 2.2.3 and 2.5).

**Alerts**
- Alerts are an explicit queued notification to super admins, not a log channel.
- Each alert key is sent at most once per 15 minutes, with a count of the suppressed repeats.
- Alerts never contain secrets.

**Sessions and cookies**
- 30 minutes idle and 12 hours absolute, on both panels.
- Remember-me is limited to the same bounds.
- Cookie defaults: `secure` and `encrypt` are on.
- Use the `__Host-` cookie prefix where the cookie path and domain allow it (ASVS 3.4.4).

**Other fixes**
- Commit the npm lockfile and run `npm audit` in CI.
- Refuse passwords over 72 bytes while bcrypt is in use.
- Throttle the Stripe webhook.
- Turn on client panel `strictAuthorization()`.
- Add a health check that fails when the backup password is empty in production.
- Confirm in tests that the existing 12-character minimum, the breached-password check and upload validation still hold.

### S2b: Stripe test and live keys (next PR)

**Moving the existing keys**
- `pk_` and `sk_` keys move by their prefix.
- `whsec_` moves with its secret key's set.
- The move writes explicit audit rows, and it runs before S2c.

**Mode changes**
- Live outside production stays refused.
- Every mode change needs step-up (already true in `ManageIntegrations`).

**Webhook**
- It verifies against both secrets.
- It processes an event only when `livemode` matches both the set that verified it and the active mode.
- Otherwise it answers 200 and logs, so Stripe does not disable the endpoint.

**In-flight payments**
- Record the mode on each payment.
- Refuse a mode switch while payments that have not finished exist.
- `StalePaymentSweep` and refunds skip payments made in the other mode.

### S2c: AES-256-GCM and Argon2id (last PR)

**GCM**
- `Encrypter::decrypt` reads one cipher only, so a fallback is needed.
- Bind a decorator that encrypts with GCM. Payloads with an empty `tag` go to a stock CBC `Encrypter` using the same keys. No hand-written crypto.
- Release order:
  1. Drain the queue.
  2. Deploy with the fallback.
  3. Run `security:reencrypt`, through model saves or explicit audit rows.
  4. Confirm zero CBC rows remain.
  5. Remove the fallback in a later release.
- No forced sign-out: the fallback still reads sessions, cookies and encrypted jobs.
- Name every place MFA secrets are encrypted. `User::casts()` has no `encrypted` cast, so find where it happens.

**Argon2id**
- Switch before launch, with no migration period. Keep `HASH_VERIFY=true`.
- Reset the synthetic passwords. Keep `rehash_on_login` off: it is off on purpose, because it would write credentials without an audit row.
- Fallback: bcrypt cost 12 with `BCRYPT_LIMIT=72`.
- The production health check confirms `PASSWORD_ARGON2ID` exists, because CI does not run on cPanel.

**Post-quantum (corrected wording)**
- The app adds no post-quantum code.
- AES-256 at rest is considered quantum-resistant.
- TLS traffic, including outbound calls to Stripe, ShipStation and Neon, stays exposed to "record now, decrypt later" until those hosts support hybrid post-quantum TLS.
- Never describe the app as "post-quantum secure".
