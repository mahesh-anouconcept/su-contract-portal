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
- [ ] Build
- [ ] Interim review (Opus)
- [ ] Final review (Fable), CI green, merge
